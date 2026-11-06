<?php

namespace App\Providers;

use App\Models\Usuario;
use App\Servicios\Facial\MotorFacialOnnx;
use App\Servicios\Facial\ProveedorFacial;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(ProveedorFacial::class, fn () => new MotorFacialOnnx(config('facial')));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->registrarMacrosMigracion();

        Relation::enforceMorphMap([
            'usuario' => Usuario::class,
        ]);

        // Las habilidades con punto ("empleados.crear") son permisos del catálogo;
        // el primer argumento opcional es la empresa: $usuario->can('empleados.crear', $empresa).
        Gate::before(function (Usuario $usuario, string $habilidad, array $argumentos) {
            if (! str_contains($habilidad, '.')) {
                return null;
            }

            return $usuario->tienePermiso($habilidad, $argumentos[0] ?? null);
        });

        RateLimiter::for('inicio-sesion', function (Request $request) {
            $usuario = Str::lower((string) $request->input('usuario'));

            return [
                Limit::perMinute(10)->by('usuario:'.$usuario.'|'.$request->ip()),
                Limit::perMinute(30)->by('ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)->by($request->user()?->getKey() ?: $request->ip()));

        // Un kiosco en hora pico: una checada cada pocos segundos, cada una con varias fotos.
        RateLimiter::for('kiosco', fn (Request $request) => Limit::perMinute(60)->by('kiosco:'.$request->attributes->get('kiosco')?->id));

        // El kiosco pregunta "¿hay alguien?" sólo cuando nota movimiento frente a la cámara.
        RateLimiter::for('kiosco-deteccion', fn (Request $request) => Limit::perMinute(90)->by('kiosco-deteccion:'.$request->attributes->get('kiosco')?->id));

        // El agente de Microsip: un latido cada 15 minutos y una orden cada vez que RH exporta.
        RateLimiter::for('agente-microsip', fn (Request $request) => Limit::perMinute(30)->by('agente-microsip:'.$request->attributes->get('agente')?->id));
    }

    private function registrarMacrosMigracion(): void
    {
        Blueprint::macro('marcasTiempo', function () {
            /** @var Blueprint $this */
            $this->timestamp('fecha_creacion')->nullable();
            $this->timestamp('fecha_actualizacion')->nullable();
        });

        Blueprint::macro('eliminacionLogica', function () {
            /** @var Blueprint $this */
            $this->timestamp('fecha_eliminacion')->nullable()->index();
        });
    }
}
