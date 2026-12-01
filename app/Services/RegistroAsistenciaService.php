<?php

namespace App\Services;

use App\Exceptions\UbicacionAsistenciaException;
use App\Models\Asistencia;
use App\Models\Horario;
use App\Models\Centro;
use App\Models\FestivoEmpresa;
use App\Models\FestivoOficial;
use App\Models\Personal;
use App\Support\HoraliaTimezones;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class RegistroAsistenciaService
{
    public function __construct(private AttendanceLocationService $locations) {}

    public function preview(Personal $personal, ?array $expectedScope = null): string
    {
        $personal = Personal::query()->with(['empresa', 'centro'])->findOrFail($personal->id);
        $this->assertEligible($personal, $expectedScope);

        $timezone = HoraliaTimezones::forCenter($personal->centro?->timezone);
        $localToday = CarbonImmutable::now('UTC')->setTimezone($timezone)->toDateString();
        $attendance = Asistencia::query()
            ->where('personal_id', $personal->id)
            ->whereDate('fecha', $localToday)
            ->first();

        if ($attendance?->llegada && ! $attendance->salida) {
            $this->assertNoOpenPause($attendance);
            return 'salida';
        }

        if ($attendance?->salida) {
            throw ValidationException::withMessages(['pin' => 'La asistencia de hoy ya está completa.']);
        }

        $overnight = $this->pendingOvernightShift($personal, $localToday)
            ?? $this->pendingCrossTimezoneShift($personal, $localToday, $timezone);
        if ($overnight) {
            $this->assertNoOpenPause($overnight[0]);
            return 'salida';
        }

        $schedule = $this->scheduleForDate($personal, Carbon::parse($localToday));
        $this->assertHolidayWorkEnabled($personal, $schedule, $localToday);

        return 'entrada';
    }

    public function register(
        Personal $personal,
        string $ip,
        ?array $coordinates = null,
        string|Closure|null $photoPath = null,
        ?string $expectedKind = null,
        ?string $range = null,
        ?array $expectedScope = null,
        bool $authorizedKiosk = false,
        mixed $accuracy = null,
    ): string {
        return DB::transaction(function () use ($personal, $ip, $coordinates, $photoPath, $expectedKind, $range, $expectedScope, $authorizedKiosk, $accuracy) {
            $personal = Personal::query()->with(['empresa', 'centro'])->lockForUpdate()->findOrFail($personal->id);
            $restricted = ! $authorizedKiosk && $personal->empresa?->restringir_checadas_fuera_rango;
            if ($restricted && $personal->activo && $personal->empresa->activa && ! $personal->centro) {
                $this->rechazarUbicacion($personal, $expectedKind, UbicacionAsistenciaException::CENTRO);
            }
            $this->assertEligible($personal, $expectedScope);
            $center = Centro::query()->whereKey($personal->centro_id)->lockForUpdate()->first();
            if (! $center) {
                throw ValidationException::withMessages(['pin' => 'No se pudo registrar la asistencia.']);
            }
            $personal->setRelation('centro', $center);
            $this->assertEligible($personal, $expectedScope);
            $timezone = HoraliaTimezones::forCenter($center->timezone);
            $utcNow = CarbonImmutable::now('UTC');
            $localNow = $utcNow->setTimezone($timezone);
            $now = Carbon::parse($localNow->format('Y-m-d H:i:s'), $timezone);
            $today = $localNow->toDateString();
            $attendance = Asistencia::query()->where('personal_id', $personal->id)->whereDate('fecha', $today)->lockForUpdate()->first();
            if (! $attendance) {
                $overnightShift = $this->pendingOvernightShift($personal, $today);
                $overnightShift ??= $this->pendingCrossTimezoneShift($personal, $today, $timezone);
                if ($overnightShift) {
                    if ($expectedKind === 'entrada') {
                        throw ValidationException::withMessages(['pin' => 'Primero registra la salida de tu jornada anterior.']);
                    }

                    [$attendance, $schedule] = $overnightShift;
                    $modality = $attendance->modalidad ?: 'PRESENCIAL';
                    [$range, $distance] = $this->locationForMark($personal, $coordinates, $range, $modality, 'salida', $restricted, $accuracy);
                    $this->assertNoOpenPause($attendance);
                    $scheduledExit = $this->scheduledExitForAttendance($schedule, $attendance, $timezone);
                    $earlyMinutes = $now->lessThan($scheduledExit) ? (int) $now->diffInMinutes($scheduledExit) : 0;
                    $photoPath = $photoPath instanceof Closure ? $photoPath() : $photoPath;
                    $attendance->update([
                        'empresa_id' => $personal->empresa_id,
                        'salida' => $now, 'latitud_salida' => $coordinates['latitud_salida'] ?? null,
                        'longitud_salida' => $coordinates['longitud_salida'] ?? null, 'ip_salida' => $ip,
                        'minutos_salida_temprano' => $earlyMinutes,
                        'rango_salida' => $range ?? ($coordinates ? null : 'Checador PIN'), 'foto_salida' => $photoPath,
                        'distancia_salida_metros' => $distance,
                        'salida_utc' => $utcNow->format('Y-m-d H:i:s'),
                        'centro_trabajo_salida_id' => $center->id, 'timezone_salida' => $timezone,
                    ]);

                    return 'salida';
                }

                if ($expectedKind === 'salida') {
                    throw ValidationException::withMessages(['pin' => 'Primero registra tu entrada de hoy.']);
                }

                $schedule = $this->scheduleForDate($personal, Carbon::parse($today, $timezone));
                $this->assertHolidayWorkEnabled($personal, $schedule, $today);
                $modality = $schedule->modalidad ?: 'PRESENCIAL';
                [$range, $distance] = $this->locationForMark($personal, $coordinates, $range, $modality, 'entrada', $restricted, $accuracy);
                $scheduledEntry = Carbon::parse($today.' '.$schedule->entrada, $timezone);
                $cutoff = $scheduledEntry->copy()->addMinutes((int) ($personal->empresa->minutos_tolerancia_entrada ?? 0));
                $lateMinutes = $now->greaterThan($cutoff) ? (int) $cutoff->diffInMinutes($now) : 0;
                $photoPath = $photoPath instanceof Closure ? $photoPath() : $photoPath;
                Asistencia::create([
                    'personal_id' => $personal->id, 'empresa_id' => $personal->empresa_id, 'fecha' => $today, 'llegada' => $now,
                    'llegada_utc' => $utcNow->format('Y-m-d H:i:s'),
                    'centro_trabajo_entrada_id' => $center->id, 'timezone_entrada' => $timezone,
                    'latitud' => $coordinates['latitud'] ?? null, 'longitud' => $coordinates['longitud'] ?? null,
                    'ip' => $ip, 'minutos_tarde' => $lateMinutes,
                    'rango_entrada' => $range ?? ($coordinates ? null : 'Checador PIN'), 'foto_entrada' => $photoPath,
                    'modalidad' => $modality,
                    'distancia_entrada_metros' => $distance,
                ]);

                return 'entrada';
            }

            if (! $attendance->llegada) {
                throw ValidationException::withMessages(['pin' => 'No se pudo registrar la asistencia.']);
            }
            if ($attendance->salida) {
                throw ValidationException::withMessages(['pin' => 'La asistencia de hoy ya está completa.']);
            }
            if ($expectedKind === 'entrada') {
                throw ValidationException::withMessages(['pin' => 'La entrada de hoy ya está registrada.']);
            }

            $schedule = $this->scheduleForDate($personal, $attendance->fecha, false);
            $modality = $attendance->modalidad ?: ($schedule?->modalidad ?: 'PRESENCIAL');
            [$range, $distance] = $this->locationForMark($personal, $coordinates, $range, $modality, 'salida', $restricted, $accuracy);
            $this->assertNoOpenPause($attendance);
            $scheduledExit = $this->scheduledExitForAttendance($schedule, $attendance, $timezone);
            $earlyMinutes = $now->lessThan($scheduledExit) ? (int) $now->diffInMinutes($scheduledExit) : 0;
            $photoPath = $photoPath instanceof Closure ? $photoPath() : $photoPath;
            $attendance->update([
                'empresa_id' => $personal->empresa_id,
                'salida' => $now, 'latitud_salida' => $coordinates['latitud_salida'] ?? null,
                'longitud_salida' => $coordinates['longitud_salida'] ?? null, 'ip_salida' => $ip,
                'minutos_salida_temprano' => $earlyMinutes,
                'rango_salida' => $range ?? ($coordinates ? null : 'Checador PIN'), 'foto_salida' => $photoPath,
                'distancia_salida_metros' => $distance,
                'salida_utc' => $utcNow->format('Y-m-d H:i:s'),
                'centro_trabajo_salida_id' => $center->id, 'timezone_salida' => $timezone,
            ]);

            return 'salida';
        });
    }

    private function locationForMark(Personal $personal, ?array $coordinates, ?string $range, string $modality, string $kind, bool $restricted, mixed $accuracy): array
    {
        $latitude = $coordinates[$kind === 'entrada' ? 'latitud' : 'latitud_salida'] ?? null;
        $longitude = $coordinates[$kind === 'entrada' ? 'longitud' : 'longitud_salida'] ?? null;
        $mustValidate = $restricted && $modality !== 'HOME_OFFICE';
        if ($mustValidate && (! is_numeric($latitude) || ! is_numeric($longitude)
            || ! is_finite((float) $latitude) || ! is_finite((float) $longitude)
            || abs((float) $latitude) > 90 || abs((float) $longitude) > 180
            || ($accuracy !== null && (! is_numeric($accuracy) || ! is_finite((float) $accuracy) || (float) $accuracy < 0)))) {
            $this->rechazarUbicacion($personal, $kind, UbicacionAsistenciaException::UBICACION);
        }

        $hasCoordinates = $latitude !== null && $longitude !== null;
        $distance = $hasCoordinates ? $this->locations->distanceFor($personal, (float) $latitude, (float) $longitude) : null;
        if ($modality === 'HOME_OFFICE') {
            return ['En rango', $distance];
        }

        $tolerance = (int) ($personal->empresa?->metros_distancia_entrada ?? 0);
        if ($mustValidate && ($distance === null || $tolerance <= 0
            || (int) $personal->centro->empresa_id !== (int) $personal->empresa_id)) {
            $this->rechazarUbicacion($personal, $kind, UbicacionAsistenciaException::CENTRO);
        }

        if ($hasCoordinates) {
            $range = $distance === null ? null : $this->locations->rangeForDistance($distance, $tolerance);
        }
        if ($mustValidate && $range === 'Fuera de rango') {
            $this->rechazarUbicacion($personal, $kind, UbicacionAsistenciaException::RANGO, $distance, $tolerance, [
                'latitud' => (float) $latitude,
                'longitud' => (float) $longitude,
            ]);
        }

        return [$range, $distance];
    }

    private function rechazarUbicacion(Personal $personal, ?string $kind, string $motivo, ?float $distancia = null, ?int $limite = null, ?array $coordenadas = null): never
    {
        Log::warning('Checada rechazada por ubicación', [
            'motivo' => $motivo,
            'accion' => $kind,
            'fecha' => now('UTC')->toIso8601String(),
            'empresa_id' => $personal->empresa_id,
            'personal_id' => $personal->id,
            'centro_id' => $personal->centro_id,
        ]);

        throw new UbicacionAsistenciaException(UbicacionAsistenciaException::alerta($motivo, $distancia, $limite, $coordenadas));
    }

    private function assertNoOpenPause(Asistencia $attendance): void
    {
        if ($attendance->pausas()->whereNull('fin')->exists()) {
            throw ValidationException::withMessages(['pin' => 'Finaliza tu pausa en curso antes de registrar la salida.']);
        }
    }

    public function holidayCommemorations(Personal $personal, CarbonInterface|string $date): Collection
    {
        $day = CarbonImmutable::parse($date);
        $start = $day->toDateString();
        $end = $day->addDay()->toDateString();
        $official = FestivoOficial::query()->where('fecha', '>=', $start)->where('fecha', '<', $end)->pluck('conmemoracion');
        $company = FestivoEmpresa::query()
            ->where('empresa_id', $personal->empresa_id)
            ->where('fecha', '>=', $start)
            ->where('fecha', '<', $end)
            ->pluck('conmemoracion');

        return $official->concat($company)->map(fn ($name) => trim((string) $name))
            ->filter()->unique()->values();
    }

    private function assertHolidayWorkEnabled(Personal $personal, $schedule, string $date): void
    {
        if ($this->holidayCommemorations($personal, $date)->isNotEmpty() && ! $schedule->trabaja_festivos) {
            throw ValidationException::withMessages([
                'pin' => 'Hoy es día festivo y no tienes habilitado trabajar en días festivos.',
            ]);
        }
    }

    private function assertEligible(Personal $personal, ?array $expectedScope): void
    {
        $centerBound = $expectedScope && array_key_exists('centro_id', $expectedScope);
        if (! $personal->activo || ! $personal->empresa?->activa
            || (! $expectedScope && ! $personal->centro?->activo)
            || ($centerBound && (! $personal->centro?->activo || (int) $personal->centro_id !== (int) $expectedScope['centro_id']))
            || ($expectedScope && (int) $personal->empresa_id !== (int) $expectedScope['empresa_id'])) {
            throw ValidationException::withMessages(['pin' => 'No se pudo registrar la asistencia.']);
        }
    }

    public function pendingOvernightAttendance(Personal $personal): ?Asistencia
    {
        $timezone = HoraliaTimezones::forCenter($personal->centro?->timezone);
        $today = CarbonImmutable::now('UTC')->setTimezone($timezone)->toDateString();
        $shift = $this->pendingOvernightShift($personal, $today)
            ?? $this->pendingCrossTimezoneShift($personal, $today, $timezone);

        return $shift[0] ?? null;
    }

    private function pendingOvernightShift(Personal $personal, ?string $localToday = null): ?array
    {
        $attendance = Asistencia::query()
            ->where('personal_id', $personal->id)
            ->whereNotNull('llegada')
            ->whereNull('salida')
            ->whereDate('fecha', '<', $localToday ?? CarbonImmutable::now('UTC')->setTimezone(HoraliaTimezones::forCenter($personal->centro?->timezone))->toDateString())
            ->orderByDesc('fecha')
            ->first();

        if (! $attendance) {
            return null;
        }

        $schedule = $this->scheduleForDate($personal, $attendance->fecha, false);
        if (! $schedule || ! $this->scheduleEndsNextDay($schedule)) {
            return null;
        }

        return [$attendance, $schedule];
    }

    private function pendingCrossTimezoneShift(Personal $personal, string $localToday, string $timezone): ?array
    {
        $currentCenterId = (int) $personal->centro_id;
        $localStart = CarbonImmutable::parse($localToday, $timezone)->startOfDay();
        $utcStart = $localStart->setTimezone('UTC')->format('Y-m-d H:i:s');
        $utcEnd = $localStart->addDay()->setTimezone('UTC')->format('Y-m-d H:i:s');
        $candidates = Asistencia::query()
            ->where('personal_id', $personal->id)
            ->whereNotNull('llegada_utc')
            ->whereNotNull('centro_trabajo_entrada_id')
            ->where('centro_trabajo_entrada_id', '<>', $currentCenterId)
            ->whereNull('salida')
            ->where('llegada_utc', '>=', $utcStart)
            ->where('llegada_utc', '<', $utcEnd)
            ->orderByDesc('llegada_utc')
            ->limit(2)
            ->get();

        if ($candidates->count() !== 1) {
            return null;
        }

        $attendance = $candidates->first();
        $schedule = $this->scheduleForDate($personal, Carbon::parse($attendance->fecha), false);

        return $schedule ? [$attendance, $schedule] : null;
    }

    private function scheduleForDate(Personal $personal, Carbon $date, bool $required = true): ?Horario
    {
        $day = $date->dayOfWeekIso;
        $schedule = in_array((string) $day, $this->diasLaborados($personal), true)
            ? $personal->horarios()->where('dia', $day)->first()
            : null;
        if (! $schedule) {
            if (! $required) {
                return null;
            }
            throw ValidationException::withMessages(['pin' => 'No tienes un horario laboral configurado para hoy.']);
        }

        return $schedule;
    }

    public function diasLaborados(Personal $personal): array
    {
        return array_filter(explode('@', (string) $personal->laborados));
    }

    public function horariosLaborales(Personal $personal): Collection
    {
        $dias = $this->diasLaborados($personal);

        return $personal->horarios->filter(fn (Horario $horario) => in_array((string) $horario->dia, $dias, true))
            ->groupBy('dia')->map(fn (Collection $rows) => $rows->first());
    }

    public function scheduleEndsNextDay($schedule): bool
    {
        return substr((string) $schedule->salida, 0, 8) <= substr((string) $schedule->entrada, 0, 8);
    }

    public function scheduledExit($schedule, string $shiftDate, string $timezone): Carbon
    {
        $scheduledExit = Carbon::parse($shiftDate.' '.$schedule->salida, $timezone);
        if ($this->scheduleEndsNextDay($schedule)) {
            $scheduledExit->addDay();
        }

        return $scheduledExit;
    }

    private function scheduledExitForAttendance($schedule, Asistencia $attendance, string $timezone): Carbon
    {
        return $this->scheduledExit($schedule, $attendance->fecha->toDateString(), $timezone);
    }
}
