<?php

namespace App\Providers;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use App\Mail\EmailSubject;
use App\Services\CapacidadApp;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        \App\Services\Justificaciones\Cambios::registrar();

        RateLimiter::for('checador-pin', function (Request $request) {
            $sessionKey = hash('sha256', (string) $request->header('X-Checador-Token'));

            return [
                Limit::perMinute(8)->by('checador-minute:' . $sessionKey),
                Limit::perHour(30)->by('checador-hour:' . $sessionKey),
            ];
        });

        $respuestaApp = static fn (string $tipo) => static function (Request $request, array $headers) use ($tipo) {
            app(CapacidadApp::class)->bloqueo($request, $tipo);

            return response()->json([
                'success' => false,
                'message' => 'Hay demasiadas solicitudes. Espera un momento antes de volver a intentar.',
            ], 429, $headers);
        };
        $appRateResponse = $respuestaApp('capacidad');
        $appSecurityResponse = $respuestaApp('proteccion');

        RateLimiter::for('app-login', function (Request $request) use ($appRateResponse, $appSecurityResponse) {
            $input = $request->input('email');
            $email = is_string($input) ? mb_strtolower(trim($input)) : '';

            return [
                Limit::perMinute(CapacidadApp::MINUTO)->by('app-login-total-ip:' . $request->ip())->response($appRateResponse),
                Limit::perMinute(20)->by('app-login-failed-ip:' . $request->ip())
                    ->after(static fn ($response) => $response->getStatusCode() === 401)->response($appSecurityResponse),
                Limit::perMinute(5)->by('app-login-email:' . hash('sha256', $email))->response($appSecurityResponse),
            ];
        });

        $sessionKey = static fn (Request $request) => (string) (
            $request->user()?->currentAccessToken()?->getKey() ?? 'unauthenticated'
        );
        $operationKey = static fn (Request $request) => $request->routeIs('api.app.pauses.*') ? 'pause' : 'attendance';
        $capacity = static function (string $key) use ($appRateResponse): array {
            return [
                Limit::perMinute(CapacidadApp::MINUTO)->by($key . ':minute')->response($appRateResponse),
                Limit::perHour(CapacidadApp::HORA)->by($key . ':hour')->response($appRateResponse),
            ];
        };

        RateLimiter::for('app-attendance-pin', function (Request $request) use ($sessionKey, $operationKey, $capacity, $appSecurityResponse) {
            $tokenId = $sessionKey($request);
            // Attendance and pause verification use the same PIN namespace. Share
            // the failed-attempt budget so switching flows does not reset it.
            $invalidPin = static fn ($response) => $request->attributes->get('app_pin_invalid') === true;

            return [
                ...$capacity('app-pin-check:' . $operationKey($request) . ':' . $tokenId),
                Limit::perMinute(8)->by('app-pin-failed-minute:' . $tokenId)->after($invalidPin)->response($appSecurityResponse),
                Limit::perHour(30)->by('app-pin-failed-hour:' . $tokenId)->after($invalidPin)->response($appSecurityResponse),
            ];
        });

        RateLimiter::for('app-attendance-write', static function (Request $request) use ($sessionKey, $operationKey, $capacity) {
            return $capacity('app-action:' . $operationKey($request) . ':' . $sessionKey($request));
        });

        ResetPassword::toMailUsing(function ($notifiable, string $token) {
            $resetUrl = route('password.reset', [
                'token' => $token,
                'email' => $notifiable->getEmailForPasswordReset(),
            ]);
            $expiration = config('auth.passwords.' . config('auth.defaults.passwords') . '.expire', 60);
            $data = [
                'appName' => config('app.name'),
                'logoUrl' => asset('assets/logos/logoLB.png'),
                'name' => $notifiable->name,
                'resetUrl' => $resetUrl,
                'expiration' => $expiration,
            ];

            return (new MailMessage)
                ->subject(EmailSubject::prefix('Restablece tu contraseña de ' . config('app.name')))
                ->view('emails.auth.password-reset', $data)
                ->text('emails.auth.password-reset-text', $data);
        });
    }
}
