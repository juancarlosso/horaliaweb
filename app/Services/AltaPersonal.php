<?php

namespace App\Services;

use App\Mail\ChecadorPinMail;
use App\Models\Horario;
use App\Models\HorarioEmpresa;
use App\Models\Personal;
use App\Models\User;
use App\Models\UserEmpresa;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class AltaPersonal
{
    private const DIAS = ['lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado', 'domingo'];

    public function crear(array $datos, int $perfil, array $dias, array $horarios, array $modalidades = [], array $festivos = []): Personal
    {
        $empresa = (int) $datos['empresa_id'];
        $datos['laborados'] = implode('@', array_values(array_map(
            fn ($n) => $n + 1, array_keys(array_intersect(self::DIAS, $dias)),
        )));

        return DB::transaction(function () use ($datos, $empresa, $perfil, $dias, $horarios, $modalidades, $festivos) {
            $datos['pin'] = ($datos['pin'] ?? null) ?: $this->pin();
            $personal = Personal::create($datos);
            $usuario = User::create([
                'name' => $datos['nombre'],
                'email' => $datos['email'],
                'profile' => $perfil,
                'password' => Str::random(48),
                'personal_id' => $personal->id,
            ]);
            UserEmpresa::create([
                'user_id' => $usuario->id,
                'empresa_id' => $empresa,
                'control_total' => $perfil === (int) config('constantes.perfilesPersonal.administrador.id', 2),
            ]);

            foreach (self::DIAS as $index => $dia) {
                if (!in_array($dia, $dias, true)) {
                    continue;
                }
                $horario = HorarioEmpresa::query()->where('empresa_id', $empresa)->findOrFail($horarios[$dia]);
                Horario::create([
                    'personal_id' => $personal->id,
                    'dia' => $index + 1,
                    'entrada' => $horario->hora_entrada,
                    'salida' => $horario->hora_salida,
                    'horario_id' => $horario->id,
                    'modalidad' => ($modalidades[$dia] ?? null) === 'HOME_OFFICE' ? 'HOME_OFFICE' : 'PRESENCIAL',
                    'trabaja_festivos' => (bool) ($festivos[$dia] ?? false),
                ]);
            }

            app(\App\Services\Justificaciones\Vigencias::class)->persona($personal->id, 'alta');
            return $personal;
        });
    }

    private function pin(): string
    {
        do {
            $pin = str_pad((string) random_int(0, 99999), 5, '0', STR_PAD_LEFT);
        } while (Personal::query()->where('pin', $pin)->exists());

        return $pin;
    }

    public function enviarAcceso(Personal $personal): array
    {
        $pinEncolado = false;
        try {
            Mail::to($personal->email, $personal->nombre)->queue(new ChecadorPinMail(
                recipientName: (string) $personal->nombre,
                pin: (string) $personal->pin,
                companyName: (string) ($personal->empresa?->nombre ?? config('app.name', 'Horalia')),
            ));
            $pinEncolado = true;
        } catch (Throwable $exception) {
            report($exception);
        }

        try {
            $password = Password::sendResetLink(['email' => $personal->email]);
            if ($password !== Password::RESET_LINK_SENT) {
                report(new RuntimeException('No fue posible enviar el correo de acceso inicial: '.$password));
            }
        } catch (Throwable $exception) {
            report($exception);
            $password = null;
        }

        return ['pin' => $pinEncolado, 'password' => $password];
    }
}
