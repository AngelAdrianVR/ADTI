<?php

namespace App\Console\Commands;

use App\Models\Holiday;
use App\Models\Payroll;
use App\Models\PayrollUser;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Recalcula el tiempo extra de los días FESTIVOS trabajados con la regla nueva:
 * festivo trabajado = TODO el tiempo trabajado menos la comida (break_minutes).
 * Antes se aplicaba el cálculo parcial de día normal (sólo lo de antes/después
 * del turno), por ejemplo 4h30m en lugar de 13h30m en un festivo.
 *
 * Por defecto corre en modo DRY-RUN: sólo informa. Con `--apply` escribe.
 *
 * Días ya aprobados/rechazados: se recalculan también (decisión del usuario).
 * Si el día estaba APROBADO se actualiza el monto aprobado para que la nómina
 * pague lo correcto; el historial de decisiones se conserva y cada cambio queda
 * registrado en el log con el antes/después.
 */
class RecalculateHolidayExtraTime extends Command
{
    protected $signature = 'payroll:recalculate-holiday-extra
                            {payroll? : ID de la catorcena (por defecto la activa)}
                            {--apply : Escribe los cambios (sin esta bandera sólo informa)}
                            {--details : Listar cada registro afectado}';

    protected $description = 'Recalcula el tiempo extra de los días festivos trabajados (festivo = tiempo completo menos comida)';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $details = (bool) $this->option('details');

        $payrollId = $this->argument('payroll') ?: null;

        $payroll = $payrollId
            ? Payroll::find((int) $payrollId)
            : Payroll::firstWhere('is_active', true);

        if (!$payroll) {
            $this->error('No se encontró la catorcena. Indica el ID: payroll:recalculate-holiday-extra 53');

            return self::FAILURE;
        }

        if (!$apply) {
            $this->warn('MODO DRY-RUN: no se escribirá nada. Usa --apply para aplicar.');
        }

        $startDate = $payroll->start_date->copy();
        $endDate = $startDate->copy()->addDays(13);

        $this->line(sprintf(
            'Catorcena %s (id %d) · %s → %s',
            $payroll->biweekly,
            $payroll->id,
            $startDate->toDateString(),
            $endDate->toDateString()
        ));

        $holidayDates = Holiday::whereBetween('date', [$startDate->toDateString(), $endDate->toDateString()])
            ->pluck('date')
            ->map(fn($d) => Carbon::parse($d)->toDateString())
            ->flip();

        if ($holidayDates->isEmpty()) {
            $this->info('La catorcena no tiene días festivos registrados. Nada que hacer.');

            return self::SUCCESS;
        }

        $rows = PayrollUser::where('payroll_id', $payroll->id)
            ->whereNotNull('check_in')
            ->whereNotNull('check_out')
            ->orderBy('date')
            ->orderBy('user_id')
            ->get()
            ->filter(fn($row) => $row->date && $holidayDates->has($row->date->toDateString()));

        if ($rows->isEmpty()) {
            $this->info('No hay registros trabajados en días festivos. Nada que hacer.');

            return self::SUCCESS;
        }

        $changed = 0;
        $approvedChanged = 0;

        foreach ($rows as $row) {
            $old = ((int) $row->extra_hours) * 60 + ((int) $row->extra_minutes);
            $new = $row->computeExtraMinutes();

            if ($new === null || $new === $old) {
                continue;
            }

            $changed++;
            $isApproved = $row->extra_hour_status === 'approved';

            if ($isApproved) {
                $approvedChanged++;
            }

            if ($details || !$apply) {
                $this->line(sprintf(
                    '  %s · user %d · %s-%s · break %d min · %s → %s%s',
                    $row->date->toDateString(),
                    $row->user_id,
                    substr((string) $row->check_in, 0, 5),
                    substr((string) $row->check_out, 0, 5),
                    (int) ($row->break_minutes ?? 0),
                    $this->fmt($old),
                    $this->fmt($new),
                    $isApproved ? '  [APROBADO: se actualiza el monto aprobado]' : ''
                ));
            }

            if (!$apply) {
                continue;
            }

            // Escribe extra_hours/extra_minutes y reinicializa el flujo
            $row->calculateExtraTime();
            $row->refresh();

            // Un día ya aprobado debe pagarse por el monto nuevo
            if ($row->extra_hour_status === 'approved') {
                $row->update([
                    'approved_extra_hours' => intdiv($new, 60),
                    'approved_extra_minutes' => $new % 60,
                ]);
            }

            // Propuesta obsoleta: el aprobador debe decidir sobre el valor nuevo
            if ($row->proposed_extra_hours !== null || $row->proposed_extra_minutes !== null) {
                $row->update([
                    'proposed_extra_hours' => null,
                    'proposed_extra_minutes' => null,
                ]);
            }

            Log::info('Festivo trabajado recalculado', [
                'payroll_id' => $payroll->id,
                'payroll_user_id' => $row->id,
                'user_id' => $row->user_id,
                'date' => $row->date->toDateString(),
                'old_minutes' => $old,
                'new_minutes' => $new,
                'was_approved' => $isApproved,
                'applied_by' => auth()->id(),
            ]);
        }

        $this->newLine();
        $this->info(sprintf(
            '%s: %d registro(s) con cambio, %d ya aprobado(s). Festivos en la catorcena: %d.',
            $apply ? 'APLICADO' : 'PROPUESTO (dry-run)',
            $changed,
            $approvedChanged,
            $holidayDates->count()
        ));

        if (!$apply && $changed > 0) {
            $this->comment('Para aplicar: repite el comando/URL agregando --apply (o &apply=1&confirm=SI).');
        }

        return self::SUCCESS;
    }

    private function fmt(int $minutes): string
    {
        return intdiv($minutes, 60) . 'h' . str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT) . 'm';
    }
}

