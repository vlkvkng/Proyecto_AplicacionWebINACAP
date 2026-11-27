<?php

namespace App\Providers;

use App\Models\AreaProveedor;
use App\Models\BajaReemplazo;
use App\Models\Compra;
use App\Models\Cotizacion;
use App\Models\Documento;
use App\Models\Entrega;
use App\Models\Equipo;
use App\Models\Falla;
use App\Models\Insumo;
use App\Models\Mantenimiento;
use App\Models\Marca;
use App\Models\ModeloEquipo;
use App\Models\Proveedor;
use App\Models\SolicitudMaterial;
use App\Models\UnidadMedida;
use App\Models\User;
use App\Policies\AreaProveedorPolicy;
use App\Policies\BajaPolicy;
use App\Policies\CatalogoPolicy;
use App\Policies\CompraPolicy;
use App\Policies\CotizacionPolicy;
use App\Policies\DocumentoPolicy;
use App\Policies\EntregaPolicy;
use App\Policies\EquipoPolicy;
use App\Policies\FallaPolicy;
use App\Policies\InsumoPolicy;
use App\Policies\IntercambioDatosPolicy;
use App\Policies\MantenimientoPolicy;
use App\Policies\ProveedorPolicy;
use App\Policies\SolicitudMaterialPolicy;
use App\Policies\UserPolicy;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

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
        RateLimiter::for('descargas', fn (Request $request): Limit => Limit::perMinute((int) config('security.rate_limits.descargas', 60))
            ->by(($request->user()?->getAuthIdentifier() ?? 'invitado').'|'.$request->ip()));

        RateLimiter::for('intercambio', fn (Request $request): Limit => Limit::perMinute((int) config('security.rate_limits.intercambio', 30))
            ->by(($request->user()?->getAuthIdentifier() ?? 'invitado').'|'.$request->ip()));

        Gate::policy(Equipo::class, EquipoPolicy::class);
        Gate::policy(Insumo::class, InsumoPolicy::class);
        Gate::policy(SolicitudMaterial::class, SolicitudMaterialPolicy::class);
        Gate::policy(Entrega::class, EntregaPolicy::class);
        Gate::policy(Compra::class, CompraPolicy::class);
        Gate::policy(Cotizacion::class, CotizacionPolicy::class);
        Gate::policy(Documento::class, DocumentoPolicy::class);
        Gate::policy(BajaReemplazo::class, BajaPolicy::class);
        Gate::policy(Proveedor::class, ProveedorPolicy::class);
        Gate::policy(Mantenimiento::class, MantenimientoPolicy::class);
        Gate::policy(Falla::class, FallaPolicy::class);
        Gate::policy(User::class, UserPolicy::class);
        Gate::policy(AreaProveedor::class, AreaProveedorPolicy::class);
        Gate::policy(Marca::class, CatalogoPolicy::class);
        Gate::policy(ModeloEquipo::class, CatalogoPolicy::class);
        Gate::policy(UnidadMedida::class, CatalogoPolicy::class);
        Gate::define('datos.exportar', [IntercambioDatosPolicy::class, 'exportar']);
        Gate::define('datos.importar', [IntercambioDatosPolicy::class, 'importar']);
    }
}
