<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Config;
use Tests\TestCase;

class SeguridadFase2Test extends TestCase
{
    public function test_cors_no_permite_credenciales_ni_origenes_comodin(): void
    {
        $this->assertFalse(Config::get('cors.supports_credentials'));
        $this->assertNotContains('*', Config::get('cors.allowed_origins'));
        $this->assertNotContains('*', Config::get('cors.allowed_methods'));
        $this->assertNotContains('*', Config::get('cors.allowed_headers'));
        $this->assertContains('OPTIONS', Config::get('cors.allowed_methods'));
    }

    public function test_plantillas_de_entorno_no_usan_comodin_en_cors(): void
    {
        foreach (['.env.example', '.env.docker.example', '.env.production.example'] as $archivo) {
            $contenido = file_get_contents(base_path($archivo));

            $this->assertStringContainsString('CORS_ALLOWED_ORIGINS=', $contenido);
            $this->assertStringNotContainsString('CORS_ALLOWED_ORIGINS=*', $contenido);
        }
    }

    public function test_plantilla_docker_unifica_scheme_y_encryption_de_correo(): void
    {
        $contenido = file_get_contents(base_path('.env.docker.example'));

        $this->assertStringContainsString('MAIL_SCHEME=null', $contenido);
        $this->assertStringContainsString('MAIL_ENCRYPTION=null', $contenido);
    }

    public function test_plantilla_produccion_usa_scheme_smtp_para_puerto_587(): void
    {
        $contenido = file_get_contents(base_path('.env.production.example'));

        $this->assertStringContainsString('MAIL_SCHEME=smtp', $contenido);
        $this->assertStringContainsString('MAIL_PORT=587', $contenido);
        $this->assertStringNotContainsString('MAIL_SCHEME=tls', $contenido);
    }

    public function test_contenedores_no_publican_servicios_en_todas_las_interfaces(): void
    {
        $contenido = file_get_contents(base_path('docker-compose.yml'));

        foreach (['127.0.0.1:${FORWARD_DB_PORT', '127.0.0.1:${MAILPIT_PORT', '127.0.0.1:${MAILPIT_SMTP_PORT'] as $valor) {
            $this->assertStringContainsString($valor, $contenido);
        }

        $this->assertStringNotContainsString('- "${FORWARD_DB_PORT:-5432}:5432"', $contenido);
        $this->assertStringNotContainsString('- "${MAILPIT_PORT:-8025}:8025"', $contenido);
    }

    public function test_contenedores_usan_usuario_no_root_y_capacidades_reducidas(): void
    {
        $dockerfile = file_get_contents(base_path('Dockerfile'));
        $compose = file_get_contents(base_path('docker-compose.yml'));
        $entrypoint = file_get_contents(base_path('docker/entrypoint.sh'));

        $this->assertStringContainsString('USER www-data', $dockerfile);
        $this->assertStringContainsString('cap_drop:', $compose);
        $this->assertStringContainsString('no-new-privileges:true', $compose);
        $this->assertStringContainsString('read_only: true', $compose);
        $this->assertStringContainsString('chmod -R 775', $entrypoint);
        $this->assertStringNotContainsString('chmod -R 777', $entrypoint);
    }
}
