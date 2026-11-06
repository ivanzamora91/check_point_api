<?php

use App\Exceptions\ErrorNegocio;
use App\Http\Middleware\AccesoEmpresa;
use App\Http\Middleware\AutenticarAgenteMicrosip;
use App\Http\Middleware\AutenticarKiosco;
use App\Http\Middleware\ContrasenaVigente;
use App\Http\Middleware\CuentaVigente;
use App\Http\Middleware\EncabezadosSeguridad;
use App\Http\Middleware\TipoUsuarioRequerido;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // La web (Next.js) llama a la API desde su servidor y reenvía la IP del cliente en X-Forwarded-For.
        $middleware->trustProxies(at: array_filter(explode(',', (string) env('PROXIES_CONFIABLES', '127.0.0.1,::1'))));

        $middleware->api(append: [EncabezadosSeguridad::class]);

        $middleware->alias([
            'cuenta.vigente' => CuentaVigente::class,
            'contrasena.vigente' => ContrasenaVigente::class,
            'acceso.empresa' => AccesoEmpresa::class,
            'tipo' => TipoUsuarioRequerido::class,
            'kiosco' => AutenticarKiosco::class,
            'agente.microsip' => AutenticarAgenteMicrosip::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $esApi = fn (Request $request) => $request->is('api/*') || $request->expectsJson();

        $exceptions->shouldRenderJsonWhen($esApi);

        // Reglas de negocio esperadas (credenciales inválidas, cuenta suspendida…): no son fallas.
        $exceptions->dontReport(ErrorNegocio::class);

        // Formato único de error: { codigo, mensaje, ... }.
        $exceptions->render(function (ValidationException $e, Request $request) use ($esApi) {
            if ($esApi($request)) {
                return respuestaError('VALIDACION', $e->getMessage(), $e->status, ['errores' => $e->errors()]);
            }
        });

        $exceptions->render(function (AuthenticationException $e, Request $request) use ($esApi) {
            if ($esApi($request)) {
                return respuestaError('NO_AUTENTICADO', 'Sesión no válida o expirada.', 401);
            }
        });

        $exceptions->render(function (AuthorizationException|AccessDeniedHttpException $e, Request $request) use ($esApi) {
            if ($esApi($request)) {
                return respuestaError('SIN_PERMISO', 'No tiene permiso para realizar esta acción.', 403);
            }
        });

        $exceptions->render(function (NotFoundHttpException $e, Request $request) use ($esApi) {
            if ($esApi($request)) {
                return respuestaError('NO_ENCONTRADO', 'El recurso solicitado no existe.', 404);
            }
        });

        $exceptions->render(function (ThrottleRequestsException $e, Request $request) use ($esApi) {
            if ($esApi($request)) {
                return respuestaError('DEMASIADOS_INTENTOS', 'Demasiadas solicitudes. Intente más tarde.', 429)
                    ->withHeaders($e->getHeaders());
            }
        });

        $exceptions->render(function (HttpException $e, Request $request) use ($esApi) {
            if ($esApi($request) && ! config('app.debug')) {
                return respuestaError('ERROR_HTTP', $e->getMessage() ?: 'Error en la solicitud.', $e->getStatusCode());
            }
        });
    })->create();
