<?php

use App\Http\Controllers\AsistenciaController;
use App\Http\Controllers\AsistenciaPausaController;
use App\Http\Controllers\Auth\ForgotPasswordController;
use App\Http\Controllers\Auth\ResetPasswordController;
use App\Http\Controllers\CentroController;
use App\Http\Controllers\ChecadorController;
use App\Http\Controllers\CompanyRegistrationController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DepartamentoController;
use App\Http\Controllers\EmpresaController;
use App\Http\Controllers\EmpresaDocumentoController;
use App\Http\Controllers\PerfilDocumentosController;
use App\Http\Controllers\FestivoEmpresaController;
use App\Http\Controllers\FestivoOficialController;
use App\Http\Controllers\HorarioEmpresaController;
use App\Http\Controllers\HorasExtrasController;
use App\Http\Controllers\ManualController;
use App\Http\Controllers\MembershipPaymentController;
use App\Http\Controllers\NovedadesController;
use App\Http\Controllers\PaymentAttemptController;
use App\Http\Controllers\PaymentHistoryController;
use App\Http\Controllers\PaymentMethodController;
use App\Http\Controllers\PersonalController;
use App\Http\Controllers\PersonalDocumentoController;
use App\Http\Controllers\VacacionesController;
use App\Http\Controllers\IncapacidadesController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PuestoController;
use App\Http\Controllers\ReporteAsistenciaController;
use App\Http\Controllers\ReporteIncidenciasController;
use App\Http\Controllers\ReporteHorasTrabajadasController;
use App\Http\Controllers\ReportesGeneradosController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\SubscriptionController;
use App\Http\Controllers\TransferenciaPagoController;
use App\Http\Middleware\EnsureActiveLinkedPersonal;
use App\Http\Middleware\ValidateChecadorToken;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

Route::middleware('guest')->group(function () {
    Route::get('/registro', [CompanyRegistrationController::class, 'create'])->name('registro.create');
    Route::post('/registro', [CompanyRegistrationController::class, 'store'])
        ->middleware('throttle:5,1')
        ->name('registro.store');
    Route::get('/registro/completado', [CompanyRegistrationController::class, 'completed'])
        ->name('registro.completado');
    Route::get('/login', [SessionController::class, 'create'])->name('login');
    Route::post('/login', [SessionController::class, 'store'])->name('login.store');
    Route::get('/password/forgot', [ForgotPasswordController::class, 'showLinkRequestForm'])->name('password.request');
    Route::post('/password/email', [ForgotPasswordController::class, 'sendResetLinkEmail'])
        ->middleware('throttle:5,1')
        ->name('password.email');
    Route::get('/password/reset/{token}', [ResetPasswordController::class, 'showResetForm'])->name('password.reset');
    Route::post('/password/reset', [ResetPasswordController::class, 'reset'])
        ->middleware('throttle:5,1')
        ->name('password.update');
});

Route::post('/logout', [SessionController::class, 'destroy'])->middleware('auth')->name('logout');
Route::middleware(['auth', EnsureActiveLinkedPersonal::class])->group(function () {
    Route::get('/home', [DashboardController::class, 'index'])->name('home');
    Route::get('/home/resumen', [DashboardController::class, 'summary'])->name('admin.summary');
    Route::get('/home/festivos', [FestivoEmpresaController::class, 'index'])->name('festivos.index');
    Route::get('/home/festivos/create', [FestivoEmpresaController::class, 'create'])->name('festivos.create');
    Route::post('/home/festivos', [FestivoEmpresaController::class, 'store'])->name('festivos.store');
    Route::get('/home/festivos/{festivo}/edit', [FestivoEmpresaController::class, 'edit'])->whereNumber('festivo')->name('festivos.edit');
    Route::put('/home/festivos/{festivo}', [FestivoEmpresaController::class, 'update'])->whereNumber('festivo')->name('festivos.update');
    Route::delete('/home/festivos/{festivo}', [FestivoEmpresaController::class, 'destroy'])->whereNumber('festivo')->name('festivos.destroy');
    Route::get('/home/festivos-oficiales', [FestivoOficialController::class, 'index'])->name('festivos-oficiales.index');
    Route::get('/home/festivos-oficiales/create', [FestivoOficialController::class, 'create'])->name('festivos-oficiales.create');
    Route::post('/home/festivos-oficiales', [FestivoOficialController::class, 'store'])->name('festivos-oficiales.store');
    Route::get('/home/festivos-oficiales/{festivo}/edit', [FestivoOficialController::class, 'edit'])->whereNumber('festivo')->name('festivos-oficiales.edit');
    Route::put('/home/festivos-oficiales/{festivo}', [FestivoOficialController::class, 'update'])->whereNumber('festivo')->name('festivos-oficiales.update');
    Route::delete('/home/festivos-oficiales/{festivo}', [FestivoOficialController::class, 'destroy'])->whereNumber('festivo')->name('festivos-oficiales.destroy');
    Route::get('/home/manual', [ManualController::class, 'index'])->name('manual.index');
    Route::get('/home/novedades', [NovedadesController::class, 'index'])->name('novedades.index');
    Route::get('/home/novedades/{identificador}', [NovedadesController::class, 'show'])
        ->where('identificador', '\\d{6}(?:\\d{4})?(?:[-_][A-Za-z0-9_-]+)?')
        ->name('novedades.show');
    Route::post('/home/empresas/{empresa}/membresia/pagar', [MembershipPaymentController::class, 'pay'])->whereNumber('empresa');
    Route::post('/home/empresas/{empresa}/suscripcion/pagar', [MembershipPaymentController::class, 'pay'])->whereNumber('empresa')->name('membership.pay');
    Route::post('/home/empresas/{empresa}/membresia/confirmar', [MembershipPaymentController::class, 'confirm'])->whereNumber('empresa');
    Route::post('/home/empresas/{empresa}/suscripcion/confirmar', [MembershipPaymentController::class, 'confirm'])->whereNumber('empresa')->name('membership.confirm');
    Route::get('/home/empresas/{empresa}/transferencia', [TransferenciaPagoController::class, 'uploadForm'])->whereNumber('empresa')->name('transferencias.upload-form');
    Route::get('/home/empresas/{empresa}/transferencia/comprobante', [TransferenciaPagoController::class, 'rejectedProof'])->whereNumber('empresa')->name('transferencias.rejected-proof');
    Route::post('/home/empresas/{empresa}/transferencia', [TransferenciaPagoController::class, 'upload'])->whereNumber('empresa')->middleware('throttle:10,1')->name('transferencias.upload');
    Route::get('/home/admin/transferencias', [TransferenciaPagoController::class, 'adminIndex'])->name('transferencias.admin.index');
    Route::get('/home/admin/transferencias/comprobantes/{proof}', [TransferenciaPagoController::class, 'reviewFile'])->whereNumber('proof')->name('transferencias.admin.file');
    Route::post('/home/admin/transferencias/{transferencia}/revisar', [TransferenciaPagoController::class, 'review'])->whereNumber('transferencia')->name('transferencias.admin.review');
    Route::get('/mi-perfil', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::put('/mi-perfil', [ProfileController::class, 'update'])->name('profile.update');
    Route::get('/mi-perfil/pin-checador', [ProfileController::class, 'pinChecador'])->name('profile.pin-checador');
    Route::get('/mis-datos', fn () => redirect()->route('profile.edit'))->name('mis-datos.index');

    // Los enlaces anteriores siguen pasando por las mismas comprobaciones de acceso.
    foreach (['mi-perfil/documentos' => 'profile.documentos.', 'mis-datos' => 'mis-datos.'] as $prefix => $name) {
        Route::prefix($prefix)->name($name)->controller(PerfilDocumentosController::class)->group(function () {
            Route::get('/institucionales/{documento}/{accion}', 'institucional')->whereNumber('documento')->whereIn('accion', ['ver', 'descargar'])->name('institucional');
            Route::get('/personales/{documento}/{accion}', 'documentoPersonal')->whereNumber('documento')->whereIn('accion', ['ver', 'descargar'])->name('personal');
            Route::get('/puesto/{puesto}/{accion}', 'descripcion')->whereNumber('puesto')->whereIn('accion', ['ver', 'descargar'])->name('puesto');
        });
    }

    Route::get('/mi-perfil/cambiar-contrasena', [ProfileController::class, 'editPassword'])->name('profile.password.edit');
    Route::put('/mi-perfil/cambiar-contrasena', [ProfileController::class, 'updatePassword'])->name('profile.password.update');
    Route::get('/mi-perfil/metodos-de-pago', [PaymentMethodController::class, 'index'])->name('payment-methods.index');
    Route::put('/mi-perfil/metodos-de-pago/modalidad', [PaymentMethodController::class, 'updateMode'])->name('payment-methods.mode');
    Route::get('/mi-perfil/suscripcion', [SubscriptionController::class, 'index'])->name('subscription.index');
    Route::post('/mi-perfil/empresas/{empresa}/suscripcion/cancelar', [SubscriptionController::class, 'cancel'])->whereNumber('empresa')->name('subscription.cancel');
    Route::delete('/mi-perfil/empresas/{empresa}/suscripcion/cancelacion', [SubscriptionController::class, 'resume'])->whereNumber('empresa')->name('subscription.resume');
    Route::get('/home/pagos', [PaymentHistoryController::class, 'index'])->name('payment-history.index');
    Route::get('/home/pagos/{payment}', [PaymentHistoryController::class, 'show'])->whereNumber('payment')->name('payment-history.show');
    Route::get('/home/pagos/{payment}/factura/{format}', [PaymentHistoryController::class, 'invoiceDocument'])
        ->whereNumber('payment')
        ->whereIn('format', ['pdf', 'xml'])
        ->name('payment-history.invoice.document');
    Route::get('/home/pagos/{payment}/facturar', [PaymentHistoryController::class, 'invoice'])->whereNumber('payment')->name('payment-history.invoice');
    Route::post('/home/pagos/{payment}/facturar', [PaymentHistoryController::class, 'storeInvoiceOptions'])->whereNumber('payment')->name('payment-history.invoice.store');
    Route::post('/mi-perfil/metodos-de-pago/setup-intent', [PaymentMethodController::class, 'setupIntent'])->name('payment-methods.setup-intent');
    Route::post('/mi-perfil/metodos-de-pago/confirm', [PaymentMethodController::class, 'completeSetup'])->name('payment-methods.confirm');
    Route::put('/mi-perfil/metodos-de-pago/{paymentMethod}/predeterminada', [PaymentMethodController::class, 'makeDefault'])->where('paymentMethod', 'pm_[A-Za-z0-9]+')->name('payment-methods.default');
    Route::delete('/mi-perfil/metodos-de-pago/{paymentMethod}', [PaymentMethodController::class, 'destroy'])->where('paymentMethod', 'pm_[A-Za-z0-9]+')->name('payment-methods.destroy');
    Route::get('/home/empresas', [EmpresaController::class, 'index'])->name('empresas.index');
    Route::get('/home/empresas/{empresa}/intentos-de-pago', [PaymentAttemptController::class, 'index'])
        ->whereNumber('empresa')
        ->name('empresas.payment-attempts.index');
    Route::get('/home/empresas/create', [EmpresaController::class, 'create'])->name('empresas.create');
    Route::post('/home/empresas', [EmpresaController::class, 'store'])->name('empresas.store');
    Route::get('/home/empresas/{empresa}/edit', [EmpresaController::class, 'edit'])->whereNumber('empresa')->name('empresas.edit');
    Route::put('/home/empresas/{empresa}', [EmpresaController::class, 'update'])->whereNumber('empresa')->name('empresas.update');
    Route::delete('/home/empresas/{empresa}', [EmpresaController::class, 'destroy'])->whereNumber('empresa')->name('empresas.destroy');
    Route::prefix('home/empresas/{empresa}/documentos')->where(['empresa' => '[0-9]+'])
        ->name('empresas.documentos.')->controller(EmpresaDocumentoController::class)->group(function () {
            Route::post('/', 'guardar')->middleware('throttle:20,1')->name('store');
            Route::get('/{documento}/{accion}', 'archivo')->whereNumber('documento')->whereIn('accion', ['ver', 'descargar'])->name('archivo');
            Route::delete('/{documento}', 'eliminar')->whereNumber('documento')->name('destroy');
        });
    Route::get('/home/centros-de-trabajo', [CentroController::class, 'index'])->name('centros.index');
    Route::get('/home/centros-de-trabajo/create', [CentroController::class, 'create'])->name('centros.create');
    Route::post('/home/centros-de-trabajo', [CentroController::class, 'store'])->name('centros.store');
    Route::get('/home/centros-de-trabajo/{centro}/edit', [CentroController::class, 'edit'])->whereNumber('centro')->name('centros.edit');
    Route::put('/home/centros-de-trabajo/{centro}', [CentroController::class, 'update'])->whereNumber('centro')->name('centros.update');
    Route::delete('/home/centros-de-trabajo/{centro}', [CentroController::class, 'destroy'])->whereNumber('centro')->name('centros.destroy');
    Route::get('/home/departamentos', [DepartamentoController::class, 'index'])->name('departamentos.index');
    Route::get('/home/departamentos/create', [DepartamentoController::class, 'create'])->name('departamentos.create');
    Route::post('/home/departamentos', [DepartamentoController::class, 'store'])->name('departamentos.store');
    Route::get('/home/departamentos/{departamento}/edit', [DepartamentoController::class, 'edit'])->whereNumber('departamento')->name('departamentos.edit');
    Route::put('/home/departamentos/{departamento}', [DepartamentoController::class, 'update'])->whereNumber('departamento')->name('departamentos.update');
    Route::delete('/home/departamentos/{departamento}', [DepartamentoController::class, 'destroy'])->whereNumber('departamento')->name('departamentos.destroy');
    Route::get('/home/puestos', [PuestoController::class, 'index'])->name('puestos.index');
    Route::get('/home/puestos/create', [PuestoController::class, 'create'])->name('puestos.create');
    Route::post('/home/puestos', [PuestoController::class, 'store'])->name('puestos.store');
    Route::get('/home/puestos/{puesto}/edit', [PuestoController::class, 'edit'])->whereNumber('puesto')->name('puestos.edit');
    Route::put('/home/puestos/{puesto}', [PuestoController::class, 'update'])->whereNumber('puesto')->name('puestos.update');
    Route::get('/home/puestos/{puesto}/descripcion/{accion}', [PuestoController::class, 'descripcion'])
        ->whereNumber('puesto')->whereIn('accion', ['ver', 'descargar'])->name('puestos.descripcion');
    Route::delete('/home/puestos/{puesto}', [PuestoController::class, 'destroy'])->whereNumber('puesto')->name('puestos.destroy');
    Route::get('/home/horarios', [HorarioEmpresaController::class, 'index'])->name('horarios.index');
    Route::get('/home/horarios/create', [HorarioEmpresaController::class, 'create'])->name('horarios.create');
    Route::post('/home/horarios', [HorarioEmpresaController::class, 'store'])->name('horarios.store');
    Route::get('/home/horarios/{horario}/edit', [HorarioEmpresaController::class, 'edit'])->whereNumber('horario')->name('horarios.edit');
    Route::put('/home/horarios/{horario}', [HorarioEmpresaController::class, 'update'])->whereNumber('horario')->name('horarios.update');
    Route::delete('/home/horarios/{horario}', [HorarioEmpresaController::class, 'destroy'])->whereNumber('horario')->name('horarios.destroy');
    Route::get('/home/personal', [PersonalController::class, 'index'])->name('personal.index');
    Route::get('/home/personal/exportar', [PersonalController::class, 'export'])->name('personal.export');
    Route::get('/home/vacaciones', [VacacionesController::class, 'index'])->name('vacaciones.index');
    Route::get('/home/vacaciones/create', [VacacionesController::class, 'create'])->name('vacaciones.create');
    Route::post('/home/vacaciones/preview', [VacacionesController::class, 'preview'])->name('vacaciones.preview');
    Route::post('/home/vacaciones', [VacacionesController::class, 'store'])->name('vacaciones.store');
    Route::delete('/home/vacaciones/{vacacion}', [VacacionesController::class, 'cancel'])->whereNumber('vacacion')->name('vacaciones.cancel');
    Route::prefix('/home/justificaciones')->name('justificaciones.')->controller(\App\Http\Controllers\JustificacionesController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/{evento}', 'show')->whereNumber('evento')->name('show');
        Route::post('/{evento}', 'resolver')->whereNumber('evento')->middleware('throttle:30,1')->name('resolver');
        Route::get('/{evento}/archivo/{archivo}', 'archivo')->whereNumber(['evento', 'archivo'])->name('archivo');
    });
    Route::prefix('/home/horas-extras')->name('horas-extras.')->controller(HorasExtrasController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/agregar', 'create')->name('create');
        Route::get('/empresas/{empresa}/empleados', 'empleados')->whereNumber('empresa')->name('empleados');
        Route::post('/', 'store')->middleware('throttle:20,1')->name('store');
        Route::get('/{horaExtra}', 'show')->whereNumber('horaExtra')->name('show');
        Route::get('/{horaExtra}/pdf', 'pdf')->whereNumber('horaExtra')->name('pdf');
        Route::post('/{horaExtra}/constancia-firmada', 'subirConstancia')->whereNumber('horaExtra')->middleware('throttle:20,1')->name('constancia.store');
        Route::get('/{horaExtra}/constancia-firmada', 'descargarConstancia')->whereNumber('horaExtra')->name('constancia.download');
    });
    Route::get('/home/incapacidades', [IncapacidadesController::class, 'index'])->name('incapacidades.index');
    Route::get('/home/incapacidades/create', [IncapacidadesController::class, 'create'])->name('incapacidades.create');
    Route::post('/home/incapacidades', [IncapacidadesController::class, 'store'])->middleware('throttle:20,1')->name('incapacidades.store');
    Route::delete('/home/incapacidades/{incapacidad}', [IncapacidadesController::class, 'cancel'])->whereNumber('incapacidad')->name('incapacidades.cancel');
    Route::get('/home/incapacidades/{incapacidad}/comprobantes/{comprobante}', [IncapacidadesController::class, 'showFile'])->whereNumber('incapacidad')->whereNumber('comprobante')->name('incapacidades.comprobantes.show');
    Route::get('/home/incapacidades/{incapacidad}/comprobantes/{comprobante}/descargar', [IncapacidadesController::class, 'downloadFile'])->whereNumber('incapacidad')->whereNumber('comprobante')->name('incapacidades.comprobantes.download');
    Route::get('/home/personal/create', [PersonalController::class, 'create'])->name('personal.create');
    Route::post('/home/personal', [PersonalController::class, 'store'])->name('personal.store');
    Route::get('/home/personal/{personal}/edit', [PersonalController::class, 'edit'])->whereNumber('personal')->name('personal.edit');
    Route::put('/home/personal/{personal}', [PersonalController::class, 'update'])->whereNumber('personal')->name('personal.update');
    Route::post('/home/personal/{personal}/documentos', [PersonalDocumentoController::class, 'store'])->whereNumber('personal')->middleware('throttle:20,1')->name('personal.documentos.store');
    Route::get('/home/personal/{personal}/documentos/{documento}', [PersonalDocumentoController::class, 'show'])->whereNumber('personal')->whereNumber('documento')->name('personal.documentos.show');
    Route::get('/home/personal/{personal}/documentos/{documento}/descargar', [PersonalDocumentoController::class, 'download'])->whereNumber('personal')->whereNumber('documento')->name('personal.documentos.download');
    Route::patch('/home/personal/{personal}/documentos/{documento}/visibilidad', [PersonalDocumentoController::class, 'visibilidad'])
        ->whereNumber('personal')->whereNumber('documento')->name('personal.documentos.visibilidad');
    Route::delete('/home/personal/{personal}/documentos/{documento}', [PersonalDocumentoController::class, 'destroy'])->whereNumber('personal')->whereNumber('documento')->name('personal.documentos.destroy');
    Route::post('/home/personal/{personal}/asignar-contrasena', [PersonalController::class, 'assignPassword'])->whereNumber('personal')->name('personal.password.assign');
    Route::post('/home/personal/{personal}/regenerar-contrasena', [PersonalController::class, 'regeneratePassword'])->whereNumber('personal')->name('personal.password.regenerate');
    Route::post('/home/personal/{personal}/reenviar-pin', [PersonalController::class, 'resendPin'])->whereNumber('personal')->middleware('throttle:5,1')->name('personal.pin.resend');
    Route::delete('/home/personal/{personal}', [PersonalController::class, 'destroy'])->whereNumber('personal')->name('personal.destroy');
    Route::get('/home/checador', [ChecadorController::class, 'index'])->name('checador.index');
    Route::post('/home/checador', [ChecadorController::class, 'store'])->middleware('throttle:10,1')->name('checador.store');
    Route::post('/home/checador/{session}/enviar-enlace', [ChecadorController::class, 'emailActivationLink'])
        ->whereNumber('session')->middleware('throttle:10,1')->name('checador.email');
    Route::get('/home/asistencias', [AsistenciaController::class, 'index'])->name('asistencia.index');
    Route::post('/home/asistencias/entrada', [AsistenciaController::class, 'markEntry'])->name('asistencia.entrada');
    Route::post('/home/asistencias/salida', [AsistenciaController::class, 'markExit'])->name('asistencia.salida');
    Route::get('/home/pausas', [AsistenciaPausaController::class, 'index'])->name('pausas.index');
    Route::post('/home/pausas/iniciar', [AsistenciaPausaController::class, 'start'])->name('pausas.start');
    Route::post('/home/pausas/finalizar', [AsistenciaPausaController::class, 'finish'])->name('pausas.finish');
    Route::get('/home/reportes/general', [ReporteAsistenciaController::class, 'index'])->name('reportes.general');
    Route::get('/home/reportes/incidencias', [ReporteIncidenciasController::class, 'index'])->name('reportes.incidencias');
    Route::get('/home/reportes/incidencias/exportar', [ReporteIncidenciasController::class, 'export'])->name('reportes.incidencias.exportar');
    Route::prefix('/home/reportes/horas-trabajadas')->name('reportes.horas-trabajadas.')->controller(ReporteHorasTrabajadasController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('throttle:10,1')->name('store');
        Route::get('/{reporte}', 'show')->whereUuid('reporte')->name('show');
        Route::get('/{reporte}/exportar', 'download')->whereUuid('reporte')->name('download');
    });
    Route::prefix('/home/reportes/generados')->name('reportes.generados.')->controller(ReportesGeneradosController::class)->group(function () {
        Route::post('/{tipoReporte}', 'store')->whereIn('tipoReporte', ['general', 'incidencias', 'departamento'])->middleware('throttle:10,1')->name('store');
        Route::get('/{reporte}', 'show')->whereUuid('reporte')->name('show');
        Route::get('/{reporte}/exportar', 'download')->whereUuid('reporte')->name('download');
        Route::get('/{reporte}/pausas/{asistencia}', 'pauses')->whereUuid('reporte')->whereNumber('asistencia')->name('pausas');
        Route::get('/{reporte}/departamento', 'departmentDetail')->whereUuid('reporte')->name('departamento');
    });
    Route::get('/home/reportes/asistencia', fn () => redirect()->route('reportes.general'))->name('reportes.asistencia');
    Route::get('/home/reportes/departamento', [ReporteAsistenciaController::class, 'byDepartment'])->name('reportes.departamento');
    Route::get('/home/reportes/departamento/detalle', [ReporteAsistenciaController::class, 'departmentDetail'])->name('reportes.departamento.detalle');
    Route::get('/home/reportes/asistencia/exportar', [ReporteAsistenciaController::class, 'export'])->name('reportes.asistencia.exportar');
    Route::get('/home/reportes/asistencias/{asistencia}/pausas', [ReporteAsistenciaController::class, 'pauseDetail'])->whereNumber('asistencia')->name('reportes.asistencia.pausas');
    Route::get('/home/{section}', [DashboardController::class, 'module'])
        ->where('section', 'empresas|centros-de-trabajo|departamentos|puestos|horarios|personal|vacaciones|incapacidades|asistencia|reportes')
        ->name('dashboard.module');
});

Route::get('/checador/activar/{session}', [ChecadorController::class, 'activate'])
    ->whereNumber('session')->middleware('signed')->name('checador.activate');
Route::get('/checador/hora', [ChecadorController::class, 'clock'])->name('checador.clock');
Route::post('/checador/validar-pin', [ChecadorController::class, 'verifyPin'])
    ->middleware([ValidateChecadorToken::class, 'throttle:checador-pin'])->name('checador.verify-pin');
Route::post('/checador/marcar', [ChecadorController::class, 'mark'])
    ->middleware([ValidateChecadorToken::class, 'throttle:12,1'])->name('checador.mark');
Route::post('/checador/pausas/validar-pin', [ChecadorController::class, 'verifyPausePin'])
    ->middleware([ValidateChecadorToken::class, 'throttle:checador-pin'])->name('checador.pauses.verify-pin');
Route::post('/checador/pausas/iniciar', [ChecadorController::class, 'startPause'])
    ->middleware([ValidateChecadorToken::class, 'throttle:12,1'])->name('checador.pauses.start');
Route::post('/checador/pausas/finalizar', [ChecadorController::class, 'finishPause'])
    ->middleware([ValidateChecadorToken::class, 'throttle:12,1'])->name('checador.pauses.finish');

$showLegalDocument = static function (string $filename, string $title) {
    return static function () use ($filename, $title) {
        $markdown = file_get_contents(resource_path('legal/'.$filename));

        abort_if($markdown === false, 404);

        return view('legal.document', [
            'title' => $title,
            'content' => Str::markdown($markdown),
        ]);
    };
};

Route::get('/', function () {
    return view('welcome');
})->name('inicio');

Route::get('/control-de-asistencia-empleados', function () {
    return view('control-asistencia');
})->name('control-asistencia.empleados');

Route::get('/reloj-checador-tablet', function () {
    return view('reloj-checador-tablet');
})->name('reloj-checador.tablet');

Route::view('/blog/como-implementar-reloj-checador-empleados', 'blog.implementacion-reloj-checador')
    ->name('blog.implementacion-reloj-checador');

Route::get('/terminos-y-condiciones', $showLegalDocument('terminos-y-condiciones.md', 'Términos y Condiciones'))
    ->name('legal.terms');

Route::get('/politica-de-privacidad', $showLegalDocument('politica-de-privacidad.md', 'Política de Privacidad'))
    ->name('legal.privacy');

Route::get('/politica-de-cookies', $showLegalDocument('politica-de-cookies.md', 'Política de Cookies'))
    ->name('legal.cookies');
