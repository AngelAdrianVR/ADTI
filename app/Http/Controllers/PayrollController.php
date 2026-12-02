<?php

namespace App\Http\Controllers;

use App\Models\ExtraHourApprovalDecision;
use App\Services\ExtraHourCostResolver;
use App\Services\ExtraHourPendingQuery;
use App\Models\Holiday;
use App\Models\Payroll;
use App\Models\PayrollComment;
use App\Models\PayrollUser;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class PayrollController extends Controller
{
    public function __construct(
        private ExtraHourPendingQuery $pendingExtraHours
    ) {}

    public function index()
    {
        $payrolls = Payroll::latest()
            ->withCount(['extraHourCosts', 'approvalGroups'])
            ->get();

        // Usuarios elegibles para el selector de recibos por rango
        $users = $this->getEligibleUsersForSelector();

        // Grupos de autorización de la catorcena en curso (para saber si el
        // usuario actual es aprobador y mostrarle el botón de horas extra)
        $currentPayroll = Payroll::query()
            ->orderByRaw('is_active DESC, start_date DESC')
            ->first();

        $currentPayrollApprovalGroups = [];
        if ($currentPayroll) {
            $currentPayrollApprovalGroups = $this->formatApprovalGroups(
                $currentPayroll->approvalGroups()->with(['employees', 'levels.approvers'])->get()
            );
        }

        return inertia('Payroll/Index', compact('payrolls', 'users', 'currentPayrollApprovalGroups'));
    }

    /**
     * Genera recibos con un rango de fechas personalizado.
     * Puede combinar días de 2 catorcenas diferentes.
     */
    public function receiptsByRange(Request $request)
    {
        $userIds = $request->input('user_ids');
        if (is_string($userIds)) {
            $userIds = explode(',', $userIds);
        }
        $request->merge(['user_ids' => $userIds]);

        $request->validate([
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'user_ids' => 'required|array|min:1',
            'user_ids.*' => 'integer',
        ]);

        $startDate = Carbon::parse($request->start_date)->startOfDay();
        $endDate = Carbon::parse($request->end_date)->endOfDay();

        // Límite razonable de días para un recibo (evita rangos absurdos)
        if ($startDate->diffInDays($endDate) + 1 > 31) {
            return back()->withErrors(['error' => 'El rango máximo permitido es de 31 días.']);
        }

        // 1. Determinar qué usuarios mostrar basado en permisos y jerarquía
        $currentUser = auth()->user();
        $query = User::whereNotIn('org_props->position', ['Dirección', 'Soporte DTW'])
            ->where('is_active', true);

        // Aplicamos la jerarquía y permisos
        if (!$currentUser->can('Ver incidencias')) {
            if (!empty($currentUser->employees_in_charge)) {
                $employeesIds = $currentUser->employees_in_charge;
                if (!in_array($currentUser->id, $employeesIds)) {
                    $employeesIds[] = $currentUser->id;
                }
                $query->whereIn('id', $employeesIds);
            } else {
                // No tiene permisos ni empleados a cargo -> no ve a nadie
                $query->whereRaw('1 = 0');
            }
        }

        $query->whereIn('id', $request->user_ids);
        $usersCollection = $query->get();
        $finalUserIds = $usersCollection->pluck('id');

        // 2. Payrolls que se solapan con el rango (una catorcena cubre [start_date, start_date + 13])
        $payrolls = Payroll::where('start_date', '<=', $endDate->toDateString())
            ->where('start_date', '>=', $startDate->copy()->subDays(13)->toDateString())
            ->orderBy('start_date')
            ->get();

        if ($payrolls->isEmpty()) {
            return back()->withErrors(['error' => 'No hay nóminas que cubran el rango de fechas seleccionado.']);
        }

        // Payroll principal = el que aporta más días al rango (para costos y grupos)
        $payroll = $payrolls->sortByDesc(function ($p) use ($startDate, $endDate) {
            $pStart = $p->start_date;
            $pEnd = $p->start_date->copy()->addDays(13);
            $overlapStart = $pStart->greaterThan($startDate) ? $pStart : $startDate;
            $overlapEnd = $pEnd->lessThan($endDate) ? $pEnd : $endDate;
            return $overlapStart->diffInDays($overlapEnd);
        })->first();

        // 3. Cargar asistencias SOLO para los usuarios filtrados y DENTRO del rango
        $allAttendances = PayrollUser::with(['approver', 'project'])
            ->whereIn('payroll_id', $payrolls->pluck('id'))
            ->whereIn('user_id', $finalUserIds)
            ->whereBetween('date', [$startDate->toDateString(), $endDate->toDateString()])
            ->get()
            ->groupBy('user_id');

        // 4. Cargar decisiones de aprobación por separado
        $payrollUserIds = $allAttendances->flatten(1)->pluck('id');
        $allDecisions = ExtraHourApprovalDecision::whereIn('payroll_user_id', $payrollUserIds)
            ->with(['approver', 'approvalLevel'])
            ->get()
            ->groupBy('payroll_user_id');

        // 5. Cargar comentarios dentro del rango
        $allComments = PayrollComment::whereIn('payroll_id', $payrolls->pluck('id'))
            ->whereIn('user_id', $finalUserIds)
            ->whereBetween('date', [$startDate->toDateString(), $endDate->toDateString()])
            ->get()
            ->groupBy('user_id');

        // 6. Festivos dentro del rango
        $holidays = Holiday::whereBetween('date', [$startDate->toDateString(), $endDate->toDateString()])->get();

        // 7. Cargar costos de hora extra del payroll principal
        $extraHourCosts = $payroll->extraHourCosts()->get();

        // 8. Cargar grupos de autorización del payroll principal
        $approvalGroups = $payroll->approvalGroups()
            ->with(['employees', 'levels.approvers'])
            ->get()
            ->map(function ($group) {
                return [
                    'id' => $group->id,
                    'name' => $group->name,
                    'employee_ids' => $group->employees->pluck('id')->values()->toArray(),
                    'levels' => $group->levels->map(function ($level) {
                        return [
                            'id' => $level->id,
                            'level' => $level->level,
                            'name' => $level->name,
                            'approvers' => $level->approvers->map(function ($approver) {
                                return [
                                    'id' => $approver->id,
                                    'name' => $approver->name,
                                    'profile_photo_url' => $approver->profile_photo_url,
                                ];
                            })->values()->toArray(),
                        ];
                    })->values()->toArray(),
                ];
            })->values()->toArray();

        // 9. Procesar cada usuario: construir los días del rango (día a día)
        $formattedUsers = $usersCollection->groupBy('id')->map(function ($userGroup) use ($startDate, $endDate, $allAttendances, $allComments, $holidays, $extraHourCosts, $approvalGroups, $allDecisions) {
            $user = $userGroup->first();

            $userAttendances = $allAttendances->get($user->id) ?? collect([]);
            $attendancesMap = $userAttendances->keyBy(function ($item) {
                return $item->date->toDateString();
            });

            // Comentarios del usuario
            $userComments = $allComments->get($user->id) ?? collect([]);
            $generalComment = $userComments->whereNull('date')->first();
            $commentsByDate = $userComments->whereNotNull('date')->keyBy(function ($item) {
                return $item->date->toDateString();
            });

            // Construir los días del rango
            $incidences = [];
            for ($date = $startDate->copy(); $date->lte($endDate); $date->addDay()) {
                $dateString = $date->toDateString();

                // Verificar festivo usando la colección optimizada. Se resuelve el modelo
                // completo para poder nombrar el festivo y marcarlo en días trabajados.
                $holiday = $holidays->first(fn($h) => $h->date->isSameDay($date));
                $isHoliday = (bool) $holiday;
                $dayOfWeek = $date->dayOfWeek;

                $payrollUser = $attendancesMap->get($dateString);

                if ($payrollUser) {
                    // Si existe registro real, usarlo. Se marca el festivo SIN tocar la
                    // incidencia guardada (atributo sólo para la respuesta JSON).
                    $payrollUser->is_holiday = $isHoliday;
                    $payrollUser->holiday_name = $holiday?->name;
                    $incidences[] = $payrollUser;
                } else {
                    // Crear objeto "dummy" para días sin registro (misma lógica que getProcessedAttendances)
                    $dummy = new PayrollUser();
                    $dummy->date = $date;
                    $dummy->user_id = $user->id;

                    if ($isHoliday) {
                        $dummy->incidence = "Día festivo";
                    } else {
                        if ($dayOfWeek == 0) { // Domingo
                            $dummy->incidence = "Domingo";
                        } else {
                            if ($date->lt(now()->startOfDay())) {
                                $dummy->incidence = 'Falta injustificada';
                            } else {
                                $dummy->incidence = 'Día normal';
                            }
                        }
                    }

                    // Marcar el festivo también en el día sin registro
                    $dummy->is_holiday = $isHoliday;
                    $dummy->holiday_name = $holiday?->name;

                    $incidences[] = $dummy;
                }
            }

            // Inyectar comentarios, costos y datos de aprobación dentro de las incidencias
            foreach ($incidences as $incidence) {
                $dateKey = $incidence->date->toDateString();
                if ($commentsByDate->has($dateKey)) {
                    $incidence->comment = $commentsByDate->get($dateKey);
                }

                // Calcular costo de hora extra para este día si tiene tiempo extra
                if ($incidence->extra_hours || $incidence->extra_minutes) {
                    $costPerHour = $this->resolveCostPerHour($incidence->date, $user->id, $extraHourCosts);

                    $incidence->cost_per_hour = $costPerHour;

                    $totalHours = ($incidence->extra_hours ?? 0) + (($incidence->extra_minutes ?? 0) / 60);
                    $incidence->extra_amount = $costPerHour ? round($totalHours * $costPerHour, 2) : 0;
                }

                // Adjuntar decisiones de aprobación
                $incidenceDecisions = $allDecisions->get($incidence->id) ?? collect([]);
                $incidence->approval_decisions = $incidenceDecisions->map(function ($dec) {
                    return [
                        'id' => $dec->id,
                        'level_id' => $dec->approval_level_id,
                        'level_name' => $dec->approvalLevel->name ?? null,
                        'approver' => [
                            'id' => $dec->approver->id,
                            'name' => $dec->approver->name,
                            'profile_photo_url' => $dec->approver->profile_photo_url,
                        ],
                        'status' => $dec->status,
                        // Auditoría del ajuste propuesto por este aprobador
                        'proposed_extra_hours' => $dec->proposed_extra_hours ?? null,
                        'proposed_extra_minutes' => $dec->proposed_extra_minutes ?? null,
                        'comments' => $dec->comments,
                        'decided_at' => $dec->decided_at,
                    ];
                })->values();

                // Columnas desnormalizadas del flujo
                $incidence->extra_hour_status = $incidence->extra_hour_status ?? 'none';
                $incidence->current_approval_level_id = $incidence->current_approval_level_id ?? null;
                // Acuerdo de tiempo extra perseguido a través de niveles
                $incidence->proposed_extra_hours = $incidence->proposed_extra_hours ?? null;
                $incidence->proposed_extra_minutes = $incidence->proposed_extra_minutes ?? null;
            }

            return [
                'user' => [
                    'id' => $user->id,
                    'code' => $user->code,
                    'name' => $user->name,
                    'org_props' => $user->org_props,
                    'paused' => $user->paused,
                    'profile_photo_url' => $user->profile_photo_url,
                    'has_attendances' => $attendancesMap->isNotEmpty(),
                ],
                'incidences' => $incidences,
                'comments' => $generalComment,
            ];
        })->values()->all();

        $payrollData = [
            'id' => $payroll->id,
            'start_date' => $payroll->start_date,
            'biweekly' => $payroll->biweekly,
            'is_active' => $payroll->is_active,
        ];

        return inertia('Payroll/PayrollReceiptTemplate', [
            'payroll' => $payrollData,
            'payrollUsers' => $formattedUsers,
            'noAttendances' => [],
            'extraHourCosts' => $extraHourCosts,
            'approvalGroups' => $approvalGroups,
            'range' => [
                'start_date' => $startDate->toDateString(),
                'end_date' => $endDate->toDateString(),
            ],
        ]);
    }

    public function show(Payroll $payroll)
    {
        $processedData = $this->getUserProcessedInfo($payroll);

        // Buscar nóminas adyacentes para la navegación
        $prevPayroll = Payroll::where('id', '<', $payroll->id)->orderBy('id', 'desc')->first();
        $nextPayroll = Payroll::where('id', '>', $payroll->id)->orderBy('id', 'asc')->first();

        // Agregar datos de navegación al array de respuesta
        $processedData['adjacentPayrolls'] = [
            'prev' => $prevPayroll ? $prevPayroll->id : null,
            'next' => $nextPayroll ? $nextPayroll->id : null,
        ];

        return inertia('Payroll/Show', $processedData);
    }

    public function prePayrollTemplate(Request $request, Payroll $payroll)
    {
        $userIds = $request->query('user_ids');
        
        if (is_string($userIds)) {
            $userIds = explode(',', $userIds);
        }

        $processedData = $this->getUserProcessedInfo($payroll, $userIds);

        return inertia('Payroll/PrePayrollTemplate',  $processedData);
    }

    public function receiptsTemplate(Request $request, Payroll $payroll)
    {
        $userIds = $request->query('user_ids');
        
        if (is_string($userIds)) {
            $userIds = explode(',', $userIds);
        }

        $processedData = $this->getUserProcessedInfo($payroll, $userIds);

        return inertia('Payroll/PayrollReceiptTemplate',  $processedData);
    }

    /**
     * Lista ligera de catorcenas por año para el selector del panel de tiempo extra.
     * Solo se devuelve id, biweekly, start_date e is_active para no saturar la respuesta.
     */
    public function catorcenas(Request $request)
    {
        $year = $request->integer('year');

        // Años que tienen al menos una nómina (para el selector de año)
        $years = Payroll::query()
            ->selectRaw('YEAR(start_date) as year')
            ->groupBy('year')
            ->orderByDesc('year')
            ->pluck('year')
            ->map(fn ($y) => (int) $y)
            ->values();

        // Catorcenas del año seleccionado (solo datos ligeros)
        $payrollsQuery = Payroll::query()->select('id', 'biweekly', 'start_date', 'is_active');
        if ($year) {
            $payrollsQuery->whereYear('start_date', $year);
        }

        $payrolls = $payrollsQuery
            ->orderBy('start_date')
            ->get()
            ->map(fn ($p) => [
                'id' => $p->id,
                'biweekly' => $p->biweekly,
                'start_date' => $p->start_date->toDateString(),
                'is_active' => (bool) $p->is_active,
            ]);

        // Catorcena "en curso": la activa o, si no hay ninguna, la más reciente
        $currentPayroll = Payroll::query()
            ->orderByRaw('is_active DESC, start_date DESC')
            ->first(['id', 'biweekly', 'start_date', 'is_active']);

        return response()->json([
            'years' => $years,
            'payrolls' => $payrolls,
            'current_payroll' => $currentPayroll ? [
                'id' => $currentPayroll->id,
                'biweekly' => $currentPayroll->biweekly,
                'start_date' => $currentPayroll->start_date->toDateString(),
                'is_active' => (bool) $currentPayroll->is_active,
            ] : null,
        ]);
    }

    /**
     * Información completa de una catorcena para el panel de tiempo extra.
     * Se carga únicamente cuando el usuario selecciona una catorcena distinta.
     */
    public function extraTimeData(Payroll $payroll)
    {
        return response()->json($this->getUserProcessedInfo($payroll));
    }

    /**
     * Registros de tiempo extra PENDIENTE dentro de un rango de fechas,
     * sin importar a qué catorcena pertenezcan.
     * Se usa desde el filtro de fechas del panel de tiempo extra.
     */
    public function extraTimeByRange(Request $request)
    {
        $request->validate([
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
        ]);

        $startDate = Carbon::parse($request->start_date)->startOfDay();
        $endDate = Carbon::parse($request->end_date)->endOfDay();

        // Rango razonable para evitar consultas excesivas
        if ($startDate->diffInDays($endDate) + 1 > 120) {
            return response()->json(['error' => 'El rango máximo permitido es de 120 días.'], 422);
        }

        $currentUser = auth()->user();

        // 1. Usuarios visibles según permisos, jerarquía organizacional y —nuevo—
        //    los grupos donde el usuario es aprobador de tiempo extra (sin esto el
        //    aprobador no veía los días que el badge le manda a autorizar).
        //    El filtro de puesto es NULL-safe: en MySQL un `NOT IN` sobre un valor
        //    NULL descarta la fila, así que sin esto un colaborador sin puesto
        //    configurado quedaba invisible para todo el mundo.
        $query = User::where(function ($q) {
                $q->whereNull('org_props->position')
                  ->orWhereNotIn('org_props->position', ['Dirección', 'Soporte DTW']);
            })
            ->where('is_active', true);
        if (!$currentUser->can('Ver incidencias')) {
            $employeesIds = array_map('intval', $currentUser->employees_in_charge ?? []);
            $employeesIds = array_values(array_unique(array_merge($employeesIds, $this->approverEmployeeIds($currentUser))));

            if (!empty($employeesIds)) {
                if (!in_array($currentUser->id, $employeesIds)) {
                    $employeesIds[] = $currentUser->id;
                }
                $query->whereIn('id', $employeesIds);
            } else {
                $query->whereRaw('1 = 0');
            }
        }
        $visibleUserIds = $query->pluck('id');

        // 2. Catorcenas que se solapan con el rango
        $payrolls = Payroll::where('start_date', '<=', $endDate->toDateString())
            ->where('start_date', '>=', $startDate->copy()->subDays(13)->toDateString())
            ->orderBy('start_date')
            ->get();

        // 3. Scope de aprobación por catorcena
        //    (null = sin jerarquía configurada → todos los visibles; [] = aprobador sin empleados)
        $scopeByPayroll = [];
        $payrollsData = [];
        foreach ($payrolls as $payroll) {
            $groups = $payroll->approvalGroups()->with(['employees', 'levels.approvers'])->get();
            $scopedIds = null;
            if ($groups->isNotEmpty()) {
                $ids = collect();
                foreach ($groups as $group) {
                    $isMyGroup = $group->levels->contains(function ($level) use ($currentUser) {
                        return $level->approvers->contains(function ($approver) use ($currentUser) {
                            return $approver->id === $currentUser->id;
                        });
                    });
                    if ($isMyGroup) {
                        $ids = $ids->merge($group->employees->pluck('id'));
                    }
                }
                $scopedIds = $ids->map(fn ($id) => (int) $id)->unique()->values();
            }
            $scopeByPayroll[$payroll->id] = $scopedIds;
            $payrollsData[] = [
                'id' => $payroll->id,
                'biweekly' => $payroll->biweekly,
                'start_date' => $payroll->start_date->toDateString(),
                'approval_groups' => $this->formatApprovalGroups($groups),
            ];
        }

        // 4. Registros con tiempo extra PENDIENTE dentro del rango (por catorcena, con su scope)
        $records = collect();
        foreach ($payrolls as $payroll) {
            $scopedIds = $scopeByPayroll[$payroll->id] ?? null;
            $payrollUserQuery = PayrollUser::with(['approver', 'project'])
                ->where('payroll_id', $payroll->id)
                ->whereIn('user_id', $visibleUserIds)
                ->whereBetween('date', [$startDate->toDateString(), $endDate->toDateString()])
                ->where(function ($q) {
                    $q->where('extra_hours', '>', 0)->orWhere('extra_minutes', '>', 0);
                })
                ->whereNull('approved_at');
            if ($scopedIds !== null) {
                $payrollUserQuery->whereIn('user_id', $scopedIds);
            }
            $records = $records->merge($payrollUserQuery->get());
        }

        if ($records->isEmpty()) {
            return response()->json(['payrolls' => $payrollsData, 'records' => []]);
        }

        // 5. Decisiones de aprobación para estos registros
        $allDecisions = ExtraHourApprovalDecision::whereIn('payroll_user_id', $records->pluck('id'))
            ->with(['approver', 'approvalLevel'])
            ->get()
            ->groupBy('payroll_user_id');

        // 6. Comentarios dentro del rango
        $allComments = PayrollComment::whereIn('payroll_id', $payrolls->pluck('id'))
            ->whereIn('user_id', $records->pluck('user_id')->unique())
            ->whereBetween('date', [$startDate->toDateString(), $endDate->toDateString()])
            ->get()
            ->groupBy(fn ($c) => $c->user_id . '_' . $c->date->toDateString());

        // 7. Datos de los usuarios para el encabezado de cada grupo
        $usersMap = User::whereIn('id', $records->pluck('user_id')->unique())
            ->get()
            ->keyBy('id');

        // 8. Formatear registros (misma forma que espera la vista unificada)
        $formatted = $records->map(function ($inc) use ($allDecisions, $allComments, $usersMap) {
            $user = $usersMap->get($inc->user_id);

            $decisions = $allDecisions->get($inc->id) ?? collect([]);
            $inc->approval_decisions = $decisions->map(function ($dec) {
                return [
                    'id' => $dec->id,
                    'level_id' => $dec->approval_level_id,
                    'level_name' => $dec->approvalLevel->name ?? null,
                    'approver' => [
                        'id' => $dec->approver->id,
                        'name' => $dec->approver->name,
                        'profile_photo_url' => $dec->approver->profile_photo_url,
                    ],
                    'status' => $dec->status,
                    // Auditoría del ajuste propuesto por este aprobador
                    'proposed_extra_hours' => $dec->proposed_extra_hours ?? null,
                    'proposed_extra_minutes' => $dec->proposed_extra_minutes ?? null,
                    'comments' => $dec->comments,
                    'decided_at' => $dec->decided_at,
                ];
            })->values();

            // Columnas desnormalizadas del flujo
            $inc->extra_hour_status = $inc->extra_hour_status ?? 'none';
            $inc->current_approval_level_id = $inc->current_approval_level_id ?? null;
            // Acuerdo de tiempo extra perseguido a través de niveles
            $inc->proposed_extra_hours = $inc->proposed_extra_hours ?? null;
            $inc->proposed_extra_minutes = $inc->proposed_extra_minutes ?? null;

            // Comentario del día
            $inc->comment = $allComments->get($inc->user_id . '_' . $inc->date->toDateString())?->first();

            return [
                'payroll_id' => $inc->payroll_id,
                'user' => [
                    'id' => $user->id,
                    'code' => $user->code,
                    'name' => $user->name,
                    'org_props' => $user->org_props,
                    'profile_photo_url' => $user->profile_photo_url,
                ],
                'incidence' => $inc,
                'date' => $inc->date->toDateString(),
                'requestedStr' => ($inc->extra_hours ?? 0) . 'h ' . ($inc->extra_minutes ?? 0) . 'm',
            ];
        })->values();

        return response()->json([
            'payrolls' => $payrollsData,
            'records' => $formatted,
        ]);
    }

    /**
     * Formatea grupos de autorización al formato anidado que consume el frontend:
     * [{id, name, employee_ids, levels: [{id, level, name, approvers}]}]
     */
    private function formatApprovalGroups($groups)
    {
        return $groups->map(function ($group) {
            return [
                'id' => $group->id,
                'name' => $group->name,
                'employee_ids' => $group->employees->pluck('id')->values()->toArray(),
                'levels' => $group->levels->map(function ($level) {
                    return [
                        'id' => $level->id,
                        'level' => $level->level,
                        'name' => $level->name,
                        'approvers' => $level->approvers->map(function ($approver) {
                            return [
                                'id' => $approver->id,
                                'name' => $approver->name,
                                'profile_photo_url' => $approver->profile_photo_url,
                            ];
                        })->values()->toArray(),
                    ];
                })->values()->toArray(),
            ];
        })->values()->toArray();
    }

    private function getEligibleUsersForSelector()
    {
        $currentUser = auth()->user();

        $query = User::whereNotIn('org_props->position', ['Dirección', 'Soporte DTW'])
            ->where('is_active', true)
            ->orderBy('name');

        if (!$currentUser->can('Ver incidencias')) {
            if (!empty($currentUser->employees_in_charge)) {
                $employeesIds = $currentUser->employees_in_charge;
                if (!in_array($currentUser->id, $employeesIds)) {
                    $employeesIds[] = $currentUser->id;
                }
                $query->whereIn('id', $employeesIds);
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        return $query->get(['id', 'name', 'code', 'org_props'])
            ->map(function ($user) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'code' => $user->code,
                    'department' => $user->org_props['department'] ?? 'General',
                ];
            })
            ->values();
    }

    private function resolveCostPerHour($dateObj, $userId, $extraHourCosts)
    {
        return app(ExtraHourCostResolver::class)->resolve($dateObj, $userId, $extraHourCosts);
    }

    /**
     * Colaboradores de los grupos donde el usuario es aprobador de algún nivel
     * (en cualquier catorcena).
     *
     * Es imprescindible para que un aprobador SIN el permiso global 'Ver incidencias'
     * pueda ver los días que el badge de la barra superior le manda a autorizar:
     * antes su lista visible era sólo `employees_in_charge`, así que podía recibir
     * "18 días en tu turno" y no verlos en el modal (ni poder decidirlos).
     *
     * @return array<int, int>
     */
    private function approverEmployeeIds(User $user): array
    {
        return DB::table('extra_hour_approval_group_user')
            ->whereIn('approval_group_id', function ($q) use ($user) {
                $q->select('l.approval_group_id')
                    ->from('extra_hour_approval_levels as l')
                    ->join('extra_hour_approval_level_user as lu', 'lu.approval_level_id', '=', 'l.id')
                    ->where('lu.user_id', $user->id);
            })
            ->distinct()
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    private function getUserProcessedInfo(Payroll $payroll, $userIds = null)
    {
        $currentUser = auth()->user();
        
        // 1. Determinar qué usuarios mostrar basado en permisos y jerarquía.
        //    El filtro de puesto es NULL-safe (en MySQL `NOT IN` sobre NULL descarta
        //    la fila): sin esto, un colaborador sin puesto configurado desaparecía
        //    de la nómina y del panel de tiempo extra para todos los usuarios.
        $query = User::where(function ($q) {
                $q->whereNull('org_props->position')
                  ->orWhereNotIn('org_props->position', ['Dirección', 'Soporte DTW']);
            })
            ->where(function ($q) use ($payroll) {
                $q->where('is_active', true)
                  ->orWhereHas('payrolls', function ($sub) use ($payroll) {
                      $sub->where('payroll_id', $payroll->id);
                  });
            });

        // Aplicamos la jerarquía y permisos
        if (!$currentUser->can('Ver incidencias')) {
            // Subordinados + colaboradores de los grupos donde es aprobador de
            // tiempo extra (si no, no podría ver ni decidir los días que el badge
            // le asigna). Si no tiene ninguno de los dos, no ve a nadie.
            $employeesIds = array_map('intval', $currentUser->employees_in_charge ?? []);
            $employeesIds = array_values(array_unique(array_merge($employeesIds, $this->approverEmployeeIds($currentUser))));

            if (!empty($employeesIds)) {
                // Solo cargar los usuarios a su cargo + a sí mismo
                if (!in_array($currentUser->id, $employeesIds)) {
                    $employeesIds[] = $currentUser->id;
                }
                $query->whereIn('id', $employeesIds);
            } else {
                // No tiene permisos, ni empleados a cargo, ni grupos de aprobación
                $query->whereRaw('1 = 0');
            }
        }

        // Si se pasaron IDs específicos para filtrar (ej. desde el buscador o para imprimir), aplicarlo
        if (!empty($userIds)) {
            $query->whereIn('id', $userIds);
        }

        // Obtener los IDs finales a procesar
        $usersCollection = $query->get();
        $finalUserIds = $usersCollection->pluck('id');

        // 2. Cargar datos SOLO para los usuarios filtrados (Optimización)
        $allAttendances = PayrollUser::with(['approver', 'project'])
            ->where('payroll_id', $payroll->id)
            ->whereIn('user_id', $finalUserIds)
            ->get()
            ->groupBy('user_id');

        // Cargar decisiones de aprobación por separado (más fiable que eager-load en Pivot)
        $payrollUserIds = $allAttendances->flatten(1)->pluck('id');
        $allDecisions = ExtraHourApprovalDecision::whereIn('payroll_user_id', $payrollUserIds)
            ->with(['approver', 'approvalLevel'])
            ->get()
            ->groupBy('payroll_user_id');

        $allComments = PayrollComment::where('payroll_id', $payroll->id)
            ->whereIn('user_id', $finalUserIds)
            ->get()
            ->groupBy('user_id');

        $endDate = $payroll->start_date->copy()->addDays(14);
        $holidays = Holiday::whereBetween('date', [$payroll->start_date, $endDate])->get();

        // 2.5 Cargar proyectos activos para vinculación por día
        $projects = \App\Models\Project::where('status', 'active')
            ->select('id', 'name', 'client')
            ->orderBy('name')
            ->get();

        // 2.6 Vínculos de la tabla pivote (varios proyectos por día laborado)
        $allProjectLinks = \App\Models\PayrollUserProject::with(['project:id,name,client', 'department:id,name'])
            ->whereIn('payroll_user_id', $payrollUserIds)
            ->get()
            ->groupBy('payroll_user_id');

        // 2.7 Departamentos (catálogo) para el selector al vincular proyectos
        $departments = \App\Models\Department::orderBy('name')->get(['id', 'name']);

        // 3. Cargar costos de hora extra configurados para esta nómina
        $extraHourCosts = $payroll->extraHourCosts()->get();

        // 4. Cargar grupos de autorización con sus aprobadores y empleados (formato anidado eficiente)
        $approvalGroups = $payroll->approvalGroups()
            ->with(['employees', 'levels.approvers'])
            ->get()
            ->map(function ($group) {
                return [
                    'id' => $group->id,
                    'name' => $group->name,
                    'employee_ids' => $group->employees->pluck('id')->values()->toArray(),
                    'levels' => $group->levels->map(function ($level) {
                        return [
                            'id' => $level->id,
                            'level' => $level->level,
                            'name' => $level->name,
                            'approvers' => $level->approvers->map(function ($approver) {
                                return [
                                    'id' => $approver->id,
                                    'name' => $approver->name,
                                    'profile_photo_url' => $approver->profile_photo_url,
                                ];
                            })->values()->toArray(),
                        ];
                    })->values()->toArray(),
                ];
            })->values()->toArray();

        $formattedUsers = $usersCollection->groupBy('id')->map(function ($userGroup) use ($payroll, $allAttendances, $allComments, $holidays, $extraHourCosts, $approvalGroups, $allDecisions, $allProjectLinks, $currentUser) {
            $user = $userGroup->first();
            
            // Pasamos collect([]) si está nulo para evitar llamadas extras a BD
            $userAttendances = $allAttendances->get($user->id) ?? collect([]);
            
            // MARCA: Determinar si el usuario tiene al menos un registro real en la BD para esta catorcena
            $hasAttendances = $userAttendances->isNotEmpty();
            
            // Obtener todos los comentarios del usuario
            $userComments = $allComments->get($user->id) ?? collect([]);
            
            // Separar el comentario general (donde date es null)
            $generalComment = $userComments->whereNull('date')->first();

            // Mapear comentarios por fecha para acceso rápido O(1)
            $commentsByDate = $userComments->whereNotNull('date')->keyBy(function($item) {
                return $item->date->toDateString();
            });

            // Procesar incidencias
            $incidences = $payroll->getProcessedAttendances($user->id, $userAttendances, $holidays);

            // Inyectar comentarios, costos y datos de aprobación dentro de las incidencias
            foreach ($incidences as $incidence) {
                // Vínculos de proyectos (varios por día) del registro real
                $incidence->projects = collect($allProjectLinks->get($incidence->id) ?? [])
                    ->map(fn ($l) => [
                        'id' => $l->id,
                        'project_id' => $l->project_id,
                        'project' => $l->project ? ['id' => $l->project->id, 'name' => $l->project->name, 'client' => $l->project->client] : null,
                        'work_type' => $l->work_type,
                        'department_id' => $l->department_id,
                        'department' => $l->department ? ['id' => $l->department->id, 'name' => $l->department->name] : null,
                        'extra_hours' => $l->extra_hours,
                        'extra_minutes' => $l->extra_minutes,
                    ])->values()->all();
                $dateKey = $incidence->date->toDateString();
                if ($commentsByDate->has($dateKey)) {
                    $incidence->comment = $commentsByDate->get($dateKey);
                }

                // Calcular costo de hora extra para este día si tiene tiempo extra
                if ($incidence->extra_hours || $incidence->extra_minutes) {
                    $dayOfWeek = $incidence->date->dayOfWeek; // 0=Dom, 6=Sáb
                    
                    // 1. Buscar costo específico para ESTE usuario (tiene prioridad)
                    $cost = $extraHourCosts->first(function ($c) use ($dayOfWeek, $user) {
                        return $c->user_id === $user->id
                            && $c->range_type === 'specific'
                            && $c->day_of_week === $dayOfWeek;
                    });
                    
                    // 2. Buscar costo por rango para ESTE usuario
                    if (!$cost) {
                        $isWeekend = ($dayOfWeek === 0 || $dayOfWeek === 6);
                        $rangeType = $isWeekend ? 'weekend' : 'weekday';
                        $cost = $extraHourCosts->first(function ($c) use ($rangeType, $user) {
                            return $c->user_id === $user->id
                                && $c->range_type === $rangeType;
                        });
                    }
                    
                    // 3. Fallback a costo general específico (user_id = null)
                    if (!$cost) {
                        $cost = $extraHourCosts->first(function ($c) use ($dayOfWeek) {
                            return $c->user_id === null
                                && $c->range_type === 'specific'
                                && $c->day_of_week === $dayOfWeek;
                        });
                    }
                    
                    // 4. Fallback a costo general por rango
                    if (!$cost) {
                        $isWeekend = ($dayOfWeek === 0 || $dayOfWeek === 6);
                        $rangeType = $isWeekend ? 'weekend' : 'weekday';
                        $cost = $extraHourCosts->first(function ($c) use ($rangeType) {
                            return $c->user_id === null
                                && $c->range_type === $rangeType;
                        });
                    }
                    
                    // Adjuntar costo por hora al objeto incidencia
                    $incidence->cost_per_hour = $cost ? (float) $cost->cost_per_hour : 0;
                    
                    // Calcular monto total de tiempo extra para este día
                    $totalHours = ($incidence->extra_hours ?? 0) + (($incidence->extra_minutes ?? 0) / 60);
                    $incidence->extra_amount = $cost ? round($totalHours * $cost->cost_per_hour, 2) : 0;
                }

                // Adjuntar decisiones de aprobación (consulta directa, más fiable)
                $incidenceDecisions = $allDecisions->get($incidence->id) ?? collect([]);
                $incidence->approval_decisions = $incidenceDecisions->map(function ($dec) {
                    return [
                        'id' => $dec->id,
                        'level_id' => $dec->approval_level_id,
                        'level_name' => $dec->approvalLevel->name ?? null,
                        'approver' => [
                            'id' => $dec->approver->id,
                            'name' => $dec->approver->name,
                            'profile_photo_url' => $dec->approver->profile_photo_url,
                        ],
                        'status' => $dec->status,
                        // Auditoría del ajuste propuesto por este aprobador
                        'proposed_extra_hours' => $dec->proposed_extra_hours ?? null,
                        'proposed_extra_minutes' => $dec->proposed_extra_minutes ?? null,
                        'comments' => $dec->comments,
                        'decided_at' => $dec->decided_at,
                    ];
                })->values();

                // Columnas desnormalizadas del flujo (vienen directo de payroll_user)
                $incidence->extra_hour_status = $incidence->extra_hour_status ?? 'none';
                $incidence->current_approval_level_id = $incidence->current_approval_level_id ?? null;
                // Acuerdo de tiempo extra perseguido a través de niveles
                $incidence->proposed_extra_hours = $incidence->proposed_extra_hours ?? null;
                $incidence->proposed_extra_minutes = $incidence->proposed_extra_minutes ?? null;

                // Permiso calculado en el SERVIDOR con la regla canónica
                // (ExtraHourPendingQuery::evaluateIncidence): el frontend usa estos
                // campos tal cual, así que no puede discrepar del badge ni del modal.
                // Un día con current_approval_level_id = NULL queda como
                // 'orphan' (sin flujo de autorización) y NUNCA como accionable.
                $incidence->approval = $this->pendingExtraHours->evaluateIncidence(
                    $incidence,
                    $approvalGroups,
                    (int) ($currentUser?->id ?? 0)
                );
            }

            return [
                'user' => [
                    'id' => $user->id,
                    'code' => $user->code,
                    'name' => $user->name,
                    'org_props' => $user->org_props,
                    'paused' => $user->paused,
                    'profile_photo_url' => $user->profile_photo_url,
                    'has_attendances' => $hasAttendances, // Pasamos la nueva marca a la vista
                ],
                'incidences' => $incidences,
                'comments' => $generalComment,
            ];
        })->values()->all();

        $payrollData = [
            'id' => $payroll->id,
            'start_date' => $payroll->start_date,
            'biweekly' => $payroll->biweekly,
            'is_active' => $payroll->is_active,
        ];

        return [
            'payroll' => $payrollData,
            'payrollUsers' => $formattedUsers,
            'noAttendances' => [],
            'extraHourCosts' => $extraHourCosts,
            'approvalGroups' => $approvalGroups,
            'projects' => $projects,
            'departments' => $departments,
            // Resumen canónico de tiempo extra del usuario actual para esta catorcena
            // (lo usan las tarjetas KPI y el modal: un solo número en todo el sistema).
            'extraTimeSummary' => $currentUser
                ? $this->pendingExtraHours->summaryForPayroll($currentUser, $payroll)
                : null,
        ];
    }


    /**
     * Reporte de personal que trabaja fuera de las instalaciones de ADTI.
     * Filtra los días con vínculos de proyecto marcados como "Trabajo externo"
     * (work_type = 'external') dentro del periodo indicado (mensual, bimestral,
     * cuatrimestral o personalizado).
     */
    public function externalWorkReport(Request $request)
    {
        $request->validate([
            'period_type' => 'required|in:monthly,bimonthly,quadrimester,custom',
            'year' => 'nullable|integer|min:2000|max:2100',
            'period_index' => 'nullable|integer|min:1|max:6',
            'month' => 'nullable|integer|min:1|max:12',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
        ]);

        [$startDate, $endDate, $rangeLabel] = $this->resolveExternalWorkRange($request);

        if (!$startDate || !$endDate) {
            return back()->withErrors(['error' => 'No fue posible calcular el rango del reporte.']);
        }

        // Días con vinculación "externa". Se agrupan por empleado/fecha: un día
        // puede tener varios proyectos externos (todos se muestran en una fila).
        $links = \App\Models\PayrollUserProject::query()
            ->where('work_type', 'external')
            ->whereHas('payrollUser', fn ($q) => $q->whereBetween('date', [
                $startDate->toDateString(),
                $endDate->toDateString(),
            ]))
            ->with([
                'project:id,name,client',
                'department:id,name',
                'payrollUser.user:id,name,code,org_props,profile_photo_path',
            ])
            ->get();

        // Visibilidad: con "Ver incidencias" ve todos; si no, solo empleados a cargo + sí mismo.
        $currentUser = auth()->user();
        $allowedUsersQuery = \App\Models\User::whereIn('id', $links->pluck('payrollUser.user_id'));
        if (!$currentUser->can('Ver incidencias')) {
            $employeeIds = $currentUser->employees_in_charge ?? [];
            if (!in_array($currentUser->id, $employeeIds)) {
                $employeeIds[] = $currentUser->id;
            }
            $allowedUsersQuery->whereIn('id', $employeeIds);
        }
        $allowedUserIds = $allowedUsersQuery->pluck('id');
        $links = $links->filter(fn ($l) => $allowedUserIds->contains($l->payrollUser->user_id))->values();

        $rows = $links
            ->groupBy(fn ($l) => $l->payroll_user_id)
            ->map(function ($group) {
                $pu = $group->first()->payrollUser;

                return [
                    'user_id' => $pu->user_id,
                    'user' => [
                        'id' => $pu->user->id,
                        'name' => $pu->user->name,
                        'code' => $pu->user->code,
                        'department' => $pu->user->org_props['department'] ?? null,
                        'profile_photo_url' => $pu->user->profile_photo_url,
                    ],
                    'date' => $pu->date->toDateString(),
                    'check_in' => $pu->check_in ? substr($pu->check_in, 0, 5) : null,
                    'check_out' => $pu->check_out ? substr($pu->check_out, 0, 5) : null,
                    'check_in_location' => $pu->check_in_location,
                    'check_out_location' => $pu->check_out_location,
                    'projects' => $group->map(fn ($l) => [
                        'id' => $l->project_id,
                        'name' => $l->project->name ?? 'Proyecto eliminado',
                        'client' => $l->project->client ?? null,
                        'department' => $l->department->name ?? null,
                    ])->values(),
                ];
            })
            ->values()
            ->sortBy(fn ($row) => $row['date'])
            ->sortBy(fn ($row) => $row['user']['name'])
            ->values()
            ->all();

        return inertia('Payroll/ExternalWorkReport', [
            'rows' => $rows,
            'period_type' => $request->period_type,
            'rangeLabel' => $rangeLabel,
            'start_date' => $startDate->toDateString(),
            'end_date' => $endDate->toDateString(),
            'total_people' => collect($rows)->pluck('user_id')->unique()->count(),
            'total_days' => count($rows),
            'generated_at' => now()->format('d/m/Y H:i'),
        ]);
    }

    /**
     * Calcula el rango [inicio, fin] y una etiqueta legible según el tipo de
     * periodo seleccionado en el reporte de personal externo.
     *
     * @return array{0: ?Carbon, 1: ?Carbon, 2: string}
     */
    private function resolveExternalWorkRange(Request $request): array
    {
        $year = (int) ($request->year ?? now()->year);
        $type = $request->period_type;

        if ($type === 'custom') {
            if (!$request->filled('start_date') || !$request->filled('end_date')) {
                return [null, null, ''];
            }
            $start = Carbon::parse($request->start_date)->startOfDay();
            $end = Carbon::parse($request->end_date)->endOfDay();

            return [$start, $end, $start->format('d/m/Y').' al '.$end->format('d/m/Y')];
        }

        $periodIndex = (int) ($request->period_index ?? 1);

        if ($type === 'monthly') {
            $month = (int) ($request->month ?? now()->month);
            $start = Carbon::create($year, $month, 1)->startOfDay();

            return [$start, $start->copy()->endOfMonth(), $start->format('F Y')];
        }

        if ($type === 'bimonthly') {
            $startMonth = (($periodIndex - 1) * 2) + 1;
            $start = Carbon::create($year, $startMonth, 1)->startOfDay();

            return [$start, $start->copy()->addMonths(1)->endOfMonth(), $start->format('F').' – '.$start->copy()->addMonths(1)->format('F Y')];
        }

        // quadrimester
        $startMonth = (($periodIndex - 1) * 4) + 1;
        $start = Carbon::create($year, $startMonth, 1)->startOfDay();

        return [$start, $start->copy()->addMonths(3)->endOfMonth(), $start->format('F').' – '.$start->copy()->addMonths(3)->format('F Y')];
    }
}