<?php

namespace App\Services;

use App\Models\Personal;
use App\Models\PersonalDocumento;
use App\Models\User;
use App\Support\HoraliaTimezones;
use Illuminate\Database\Eloquent\Builder;

class PerfilPersonalService
{
    public function __construct(private RegistroAsistenciaService $asistencia) {}

    public function personalDe(User $user): ?Personal
    {
        $personal = $user->personal?->loadMissing('empresa');

        return $personal?->activo && $personal->empresa ? $personal : null;
    }

    public function datos(Personal $personal): array
    {
        $personal->load(['centro', 'departamento', 'puesto', 'horarios.horarioEmpresa']);
        $empresaId = $personal->empresa_id;
        $centro = $empresaId && $personal->centro?->empresa_id === $empresaId ? $personal->centro : null;
        $departamento = $empresaId && $personal->departamento?->empresa_id === $empresaId ? $personal->departamento : null;
        $puesto = $empresaId && $personal->puesto?->empresa_id === $empresaId ? $personal->puesto : null;
        $zona = HoraliaTimezones::forCenter($centro?->timezone);
        $horarios = $this->asistencia->horariosLaborales($personal);

        return [
            'personal' => $personal,
            'centro' => $centro,
            'departamento' => $departamento,
            'puesto' => $puesto,
            'zonaHoraria' => HoraliaTimezones::mexicoOptions()[$zona] ?? $zona,
            'diasLaborados' => $this->asistencia->diasLaborados($personal),
            'horarios' => $horarios,
            'diasConSalidaSiguiente' => $horarios->filter(fn ($horario) => $this->asistencia->scheduleEndsNextDay($horario)),
            'institucionales' => $personal->empresa?->documentosInstitucionales()->latest('id')->get()->groupBy('tipo'),
            'expediente' => $personal->empresa ? $this->expediente($personal)->latest('id')->get()->groupBy('tipo') : null,
        ];
    }

    public function expediente(Personal $personal): Builder
    {
        return PersonalDocumento::query()->where('empresa_id', $personal->empresa_id)
            ->where('personal_id', $personal->id)->where('visible_para_empleado', true);
    }
}
