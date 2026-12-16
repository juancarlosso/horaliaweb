<?php

namespace App\Console\Commands;

use App\Models\Centro;
use App\Models\Empresa;
use App\Models\HorarioEmpresa;
use App\Models\Personal;
use App\Models\Puesto;
use App\Models\User;
use App\Services\AltaPersonal;
use App\Support\ListaPersonalXlsx;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use RuntimeException;
use Throwable;

final class ImportarPersonal extends Command
{
    protected $signature = 'horalia:importar-personal {archivo : Nombre del archivo, por ejemplo 198.xlsx}';
    protected $description = 'Previsualiza o da de alta personal desde un Excel privado cuyo nombre indica el ID de empresa';

    private const TURNOS = [
        'docente' => ['Docentes-15.30', '07:30', '15:30', 'Docente'],
        'directivo' => ['Administrativos', '08:00', '16:00', 'Directivo'],
        'administrativo' => ['Administrativos', '08:00', '16:00', 'Administrativo'],
    ];
    private const ENTRE_SEMANA = ['lunes', 'martes', 'miércoles', 'jueves', 'viernes'];

    public function handle(ListaPersonalXlsx $lector, AltaPersonal $alta): int
    {
        try {
            $nombre = (string) $this->argument('archivo');
            if (!preg_match('/\A([1-9]\d{0,17})\.xlsx\z/', $nombre, $match)) {
                throw new RuntimeException('Usa solo el nombre con el ID de empresa, por ejemplo 198.xlsx.');
            }
            $empresaId = (int) $match[1];
            $directorio = realpath(storage_path('app/private/importaciones'));
            $ruta = $directorio ? realpath($directorio.DIRECTORY_SEPARATOR.$nombre) : false;
            if (!$ruta || dirname($ruta) !== $directorio || basename($ruta) !== $nombre || !is_file($ruta) || !is_readable($ruta)) {
                throw new RuntimeException('El Excel debe estar en storage/app/private/importaciones y no ser un enlace a otro archivo.');
            }

            $personas = $this->consolidar($lector->leer($ruta));
            $exclusiones = $this->leerExclusiones($directorio, $empresaId, $personas);
            $plan = $this->plan($empresaId, $personas, $exclusiones);
            $this->info("Empresa {$empresaId}: {$plan['empresa']->nombre}. Centro: {$plan['centro']->nombre} (ID {$plan['centro']->id}).");
            $this->line(count($personas).' personas únicas; '.count($plan['nuevos']).' altas nuevas; '.$plan['existentes'].' existentes, sin cambios.');
            if ($plan['omitidos']) {
                $this->warn($plan['omitidos'].' cuentas de otra empresa quedarán pendientes, sin cambios ni correos.');
            }
            foreach (collect($plan['nuevos'])->countBy('puesto') as $puesto => $cantidad) {
                [$turno, $entrada, $salida] = self::TURNOS[$puesto];
                $dias = $puesto !== 'docente' ? self::ENTRE_SEMANA : config('importacion_personal.dias_docentes', []);
                $dias = $dias ? implode(', ', $dias) : 'días docentes pendientes de confirmar';
                $this->line("{$cantidad} {$puesto}: {$turno}, {$entrada} a {$salida} ({$dias}).");
            }

            if (!$this->input->isInteractive() || !$plan['nuevos']) {
                $this->comment('No se hicieron cambios ni se enviaron correos.');
                return self::SUCCESS;
            }

            $diasDocentes = config('importacion_personal.dias_docentes', []);
            if (collect($plan['nuevos'])->contains('puesto', 'docente') && !$diasDocentes) {
                throw new RuntimeException('Confirma primero los días de los docentes en config/importacion_personal.php.');
            }
            if (array_diff($diasDocentes, ['lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado', 'domingo'])) {
                throw new RuntimeException('La configuración de días de docentes contiene un día inválido.');
            }
            $perfil = (int) config('constantes.perfilesPersonal.empleado_regular.id');
            if ($perfil < 1 || $perfil === (int) config('constantes.perfilesPersonal.administrador.id')) {
                throw new RuntimeException('No se pudo determinar el perfil Empleado Regular.');
            }
            if (!$this->confirm("¿Confirmas las altas y sus correos de acceso para la empresa {$empresaId}?", false)) {
                $this->comment('Cancelado: no se hicieron cambios ni se enviaron correos.');
                return self::SUCCESS;
            }

            $altas = DB::transaction(function () use ($empresaId, $personas, $plan, $alta, $perfil, $diasDocentes, $exclusiones) {
                Empresa::query()->whereKey($empresaId)->lockForUpdate()->firstOrFail();
                $vigente = $this->plan($empresaId, $personas, $exclusiones);
                if ($plan['centro']->id !== $vigente['centro']->id || $plan['nuevos'] !== $vigente['nuevos'] || $plan['omitidos'] !== $vigente['omitidos']) {
                    throw new RuntimeException('Cambió la vista previa; vuelve a ejecutar la importación.');
                }

                $catalogos = [];
                foreach (array_unique(array_column($vigente['nuevos'], 'puesto')) as $tipo) {
                    [$nombre, $entrada, $salida, $puestoNombre] = self::TURNOS[$tipo];
                    $turno = $this->horarioExistente($empresaId, $nombre, $entrada, $salida);
                    $turno ??= HorarioEmpresa::create([
                        'empresa_id' => $empresaId, 'nombre_horario' => $nombre,
                        'hora_entrada' => $entrada, 'hora_salida' => $salida,
                    ]);
                    $puesto = Puesto::query()->firstOrCreate(
                        ['empresa_id' => $empresaId, 'nombre' => $puestoNombre],
                        ['activo' => true],
                    );
                    if (!$puesto->activo) {
                        throw new RuntimeException("El puesto {$puestoNombre} está inactivo; no se modificó.");
                    }
                    $catalogos[$tipo] = [$turno->id, $puesto->id];
                }

                $altas = [];
                foreach ($vigente['nuevos'] as $persona) {
                    [$turnoId, $puestoId] = $catalogos[$persona['puesto']];
                    $dias = $persona['puesto'] !== 'docente' ? self::ENTRE_SEMANA : $diasDocentes;
                    $altas[$persona['fila']] = $alta->crear([
                        'empresa_id' => $empresaId,
                        'centro_id' => $vigente['centro']->id,
                        'puesto_id' => $puestoId,
                        'nombre' => $persona['nombre'],
                        'email' => $persona['email'],
                    ], $perfil, $dias, array_fill_keys($dias, $turnoId));
                }

                return $altas;
            });
        } catch (RuntimeException $exception) {
            // Las excepciones de BD no se imprimen: pueden incluir correo o PIN.
            if ($exception instanceof \Illuminate\Database\QueryException || $exception instanceof \Illuminate\Database\Eloquent\ModelNotFoundException) {
                $this->error('No se pudo completar la operación de base de datos. No se enviaron correos.');
            } else {
                $this->error($exception->getMessage());
            }
            return self::FAILURE;
        } catch (Throwable $exception) {
            $this->error('No se pudo preparar o completar la importación. No se enviaron correos.');
            return self::FAILURE;
        }

        $fallos = 0;
        foreach ($altas as $fila => $empleado) {
            $correo = $alta->enviarAcceso($empleado);
            if (!$correo['pin'] || $correo['password'] !== Password::RESET_LINK_SENT) {
                $fallos++;
                $faltantes = implode(' y ', array_filter([
                    !$correo['pin'] ? 'PIN' : null,
                    $correo['password'] !== Password::RESET_LINK_SENT ? 'enlace de contraseña' : null,
                ]));
                $this->warn("Fila {$fila}, alta {$empleado->id}: queda pendiente {$faltantes}. Reenvíalo desde Personal.");
            }
        }
        $this->info(count($altas)." altas guardadas; {$fallos} con algún correo pendiente. No se modificaron cuentas existentes.");

        return $fallos ? self::FAILURE : self::SUCCESS;
    }

    private function consolidar(array $filas): array
    {
        $porCorreo = [];
        foreach ($filas as $fila) {
            $n = $fila['fila'];
            if ($fila['nombre'] === '' || mb_strlen($fila['nombre']) > 255 || mb_strlen($fila['email']) > 255
                || !filter_var($fila['email'], FILTER_VALIDATE_EMAIL) || !isset(self::TURNOS[$fila['puesto']])) {
                throw new RuntimeException("Fila {$n}: revisa el nombre, el correo y que el puesto sea docente, directivo o administrativo.");
            }
            $correo = $fila['email'];
            if (isset($porCorreo[$correo]) && mb_strtolower($porCorreo[$correo]['nombre']) !== mb_strtolower($fila['nombre'])) {
                throw new RuntimeException("Fila {$n}: el mismo correo aparece con nombres distintos; corrige el Excel.");
            }
            if (!isset($porCorreo[$correo]) || ($fila['puesto'] === 'directivo' && $porCorreo[$correo]['puesto'] !== 'directivo')) {
                $porCorreo[$correo] = $fila;
            }
        }

        return array_values($porCorreo);
    }

    private function plan(int $empresaId, array $personas, array $exclusiones): array
    {
        $empresa = Empresa::query()->find($empresaId);
        if (!$empresa) {
            throw new RuntimeException("No existe la empresa {$empresaId} en este ambiente.");
        }
        $centro = Centro::query()->where('empresa_id', $empresaId)->where('activo', true)->orderBy('id')->first();
        if (!$centro) {
            throw new RuntimeException("La empresa {$empresaId} no tiene ningún centro de trabajo activo.");
        }
        $correos = array_column($personas, 'email');
        $personal = Personal::query()->whereIn(DB::raw('LOWER(email)'), $correos)->get()->groupBy(fn ($p) => mb_strtolower($p->email));
        $usuarios = User::query()->whereIn(DB::raw('LOWER(email)'), $correos)->get()->groupBy(fn ($u) => mb_strtolower($u->email));
        $nuevos = [];
        $existentes = 0;
        $omitidos = 0;
        foreach ($personas as $p) {
            $enPersonal = $personal->get($p['email'], collect());
            $enUsuarios = $usuarios->get($p['email'], collect());
            if (isset($exclusiones[$p['email']])) {
                if ($enPersonal->count() !== 1 || $enUsuarios->count() !== 1
                    || (int) $enPersonal[0]->empresa_id !== $exclusiones[$p['email']]
                    || (int) $enUsuarios[0]->personal_id !== (int) $enPersonal[0]->id) {
                    throw new RuntimeException("Fila {$p['fila']}: cambió la cuenta excluida; revisa la lista antes de continuar.");
                }
                $omitidos++;
                continue;
            }
            if ($enPersonal->isEmpty() && $enUsuarios->isEmpty()) {
                $nuevos[] = $p;
                continue;
            }
            if ($enPersonal->count() === 1 && $enUsuarios->count() === 1
                && (int) $enPersonal[0]->empresa_id === $empresaId && (int) $enUsuarios[0]->personal_id === (int) $enPersonal[0]->id) {
                $existentes++;
                continue;
            }
            throw new RuntimeException("Fila {$p['fila']}: el correo ya existe con otra cuenta o empresa. No se harán cambios.");
        }

        foreach (array_unique(array_column($nuevos, 'puesto')) as $tipo) {
            [$nombre, $entrada, $salida] = self::TURNOS[$tipo];
            $this->horarioExistente($empresaId, $nombre, $entrada, $salida);
        }

        return ['empresa' => $empresa, 'centro' => $centro, 'nuevos' => $nuevos, 'existentes' => $existentes, 'omitidos' => $omitidos];
    }

    private function leerExclusiones(string $directorio, int $empresaId, array $personas): array
    {
        // Lista privada opcional: correo => empresa de la cuenta que debe quedar intacta.
        $nombre = $empresaId.'.excluir.json';
        $archivo = $directorio.DIRECTORY_SEPARATOR.$nombre;
        if (!file_exists($archivo) && !is_link($archivo)) {
            return [];
        }
        if (realpath($archivo) !== $archivo || !is_file($archivo) || !is_readable($archivo) || filesize($archivo) > 32_768) {
            throw new RuntimeException('La lista privada de exclusiones no es válida.');
        }
        $exclusiones = json_decode(file_get_contents($archivo), true);
        if (!is_array($exclusiones)) {
            throw new RuntimeException('La lista privada de exclusiones debe ser un JSON de correos y empresas.');
        }
        $correos = array_column($personas, 'email');
        foreach ($exclusiones as $correo => $origen) {
            if (!in_array($correo, $correos, true) || !is_int($origen) || $origen < 1 || $origen === $empresaId) {
                throw new RuntimeException('La lista privada de exclusiones no corresponde a esta importación.');
            }
        }

        return $exclusiones;
    }

    private function horarioExistente(int $empresaId, string $nombre, string $entrada, string $salida): ?HorarioEmpresa
    {
        $turno = HorarioEmpresa::query()->where('empresa_id', $empresaId)->where('nombre_horario', $nombre)->orderBy('id')->first();
        if ($turno && (substr((string) $turno->hora_entrada, 0, 5) !== $entrada
            || substr((string) $turno->hora_salida, 0, 5) !== $salida)) {
            throw new RuntimeException("Ya existe el horario {$nombre} con otras horas; no se modificó.");
        }

        return $turno;
    }
}
