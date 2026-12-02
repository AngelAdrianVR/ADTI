<?php

namespace Tests\Feature;

use App\Models\Holiday;
use App\Models\Payroll;
use App\Models\PayrollUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Regla de días festivos trabajados: TODO el tiempo trabajado (menos la comida)
 * se paga como tiempo extra, y el día se marca como festivo en la pre-nómina sin
 * modificar la incidencia guardada.
 */
class HolidayExtraTimeTest extends TestCase
{
    use RefreshDatabase;

    protected User $employee;
    protected Payroll $payroll;
    protected Holiday $holiday;

    // Lunes (día hábil) para probar que la regla de festivo gana a la de día normal
    protected string $date = '2026-11-16';

    protected function setUp(): void
    {
        parent::setUp();

        $this->employee = User::factory()->create([
            'org_props' => [
                'position' => 'Operador',
                'department' => 'Producción',
                'work_shift' => 'Turno 3 (09:00 - 18:00)',
                'vacations' => 12,
            ],
        ]);

        $this->payroll = Payroll::create([
            'start_date' => $this->date,
            'biweekly' => 1,
            'is_active' => true,
        ]);

        $this->holiday = Holiday::create([
            'name' => 'Día de la Revolución Mexicana',
            'date' => $this->date,
            'is_active' => true,
        ]);
    }

    private function makeAttendance(array $attributes = []): PayrollUser
    {
        return PayrollUser::create(array_merge([
            'user_id' => $this->employee->id,
            'payroll_id' => $this->payroll->id,
            'date' => $this->date,
            'check_in' => '07:00',
            'check_out' => '20:30',
            'incidence' => 'Día normal',
        ], $attributes));
    }

    public function test_worked_holiday_pays_the_whole_span()
    {
        $attendance = $this->makeAttendance();

        $this->assertTrue($attendance->isHolidayDay());
        // 07:00 → 20:30 = 810 min (13h 30m)
        $this->assertSame(810, $attendance->computeExtraMinutes());

        $attendance->calculateExtraTime();

        $attendance->refresh();
        $this->assertSame(13, (int) $attendance->extra_hours);
        $this->assertSame(30, (int) $attendance->extra_minutes);
    }

    public function test_worked_holiday_subtracts_the_break()
    {
        $attendance = $this->makeAttendance(['break_minutes' => 60]);

        // 810 min - 60 min de comida = 12h 30m
        $this->assertSame(750, $attendance->computeExtraMinutes());
    }

    public function test_worked_holiday_on_weekend_uses_the_holiday_rule()
    {
        // Sábado 2026-11-21 (fin de semana) con festivo registrado
        $attendance = $this->makeAttendance([
            'date' => '2026-11-21',
            'break_minutes' => 30,
        ]);

        Holiday::create([
            'name' => 'Festivo de prueba',
            'date' => '2026-11-21',
            'is_active' => true,
        ]);

        // 810 min - 30 min = 13h
        $this->assertSame(780, $attendance->computeExtraMinutes());
    }

    public function test_normal_workday_keeps_the_shift_boundary_rule()
    {
        // Martes 2026-11-17 sin festivo: sólo lo de antes/después del turno 09:00-18:00
        $attendance = $this->makeAttendance(['date' => '2026-11-17']);

        $this->assertFalse($attendance->isHolidayDay());
        // 07:00-09:00 (120) + 18:00-20:30 (150) = 4h 30m
        $this->assertSame(270, $attendance->computeExtraMinutes());
    }

    public function test_processed_attendances_flags_worked_holiday_without_touching_incidence()
    {
        $this->makeAttendance();

        $processed = $this->payroll->getProcessedAttendances($this->employee->id);

        $day = collect($processed)->first(fn($d) => $d->date->toDateString() === $this->date);

        $this->assertNotNull($day);
        $this->assertTrue((bool) $day->is_holiday);
        $this->assertSame('Día de la Revolución Mexicana', $day->holiday_name);
        $this->assertSame('Día normal', $day->incidence);
        $this->assertSame('07:00', $day->check_in);
    }

    public function test_processed_attendances_creates_holiday_dummy_for_days_without_record()
    {
        $processed = $this->payroll->getProcessedAttendances($this->employee->id);

        $day = collect($processed)->first(fn($d) => $d->date->toDateString() === $this->date);

        $this->assertNotNull($day);
        $this->assertSame('Día festivo', $day->incidence);
        $this->assertTrue((bool) $day->is_holiday);
        $this->assertNull($day->check_in);
    }

    public function test_command_dry_run_does_not_write_changes()
    {
        $attendance = $this->makeAttendance();

        $this->artisan('payroll:recalculate-holiday-extra', ['payroll' => $this->payroll->id])
            ->expectsOutputToContain('DRY-RUN')
            ->assertSuccessful();

        $attendance->refresh();
        $this->assertSame(0, (int) $attendance->extra_hours);
        $this->assertSame(0, (int) $attendance->extra_minutes);
    }

    public function test_command_apply_updates_hours_and_approved_amount()
    {
        $attendance = $this->makeAttendance([
            'extra_hours' => 4,
            'extra_minutes' => 30,
            'extra_hour_status' => 'approved',
            'approved_extra_hours' => 4,
            'approved_extra_minutes' => 30,
            'approved_at' => now(),
        ]);

        $this->artisan('payroll:recalculate-holiday-extra', [
            'payroll' => $this->payroll->id,
            '--apply' => true,
        ])->assertSuccessful();

        $attendance->refresh();
        $this->assertSame(13, (int) $attendance->extra_hours);
        $this->assertSame(30, (int) $attendance->extra_minutes);
        // El día sigue aprobado y el monto aprobado se actualiza al valor correcto
        $this->assertSame('approved', $attendance->extra_hour_status);
        $this->assertSame(13, (int) $attendance->approved_extra_hours);
        $this->assertSame(30, (int) $attendance->approved_extra_minutes);
    }
}
