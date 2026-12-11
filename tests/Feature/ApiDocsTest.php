<?php

namespace Tests\Feature;

use Tests\TestCase;

class ApiDocsTest extends TestCase
{
    /**
     * Verifica que el endpoint /api/docs sirva un documento OpenAPI válido y alineado con RegistroRequest.
     */
    public function test_api_docs_devuelve_openapi_valido_con_registro_corregido(): void
    {
        $response = $this->get('/api/docs');

        $response->assertStatus(200);

        $data = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertIsArray($data);
        $this->assertArrayHasKey('openapi', $data);
        $this->assertArrayHasKey('paths', $data);
        $this->assertArrayHasKey('/api/portafolio', $data['paths']);
        $this->assertArrayHasKey('/api/auth/registro', $data['paths']);

        $schema = $data['paths']['/api/auth/registro']['post']['requestBody']['content']['application/json']['schema'];

        $this->assertSame(['nombres', 'apellidos', 'correo', 'contrasena'], $schema['required']);

        $propiedades = $schema['properties'];
        $this->assertArrayHasKey('nombres', $propiedades);
        $this->assertArrayHasKey('apellidos', $propiedades);
        $this->assertArrayHasKey('correo', $propiedades);
        $this->assertArrayHasKey('contrasena', $propiedades);
        $this->assertArrayNotHasKey('correo_institucional', $propiedades);
        $this->assertArrayNotHasKey('codigo_estudiante', $propiedades);
        $this->assertArrayNotHasKey('password', $propiedades);
        $this->assertArrayNotHasKey('password_confirmation', $propiedades);
    }

    public function test_swagger_ui_y_docs_responden_en_entorno_no_productivo(): void
    {
        $this->get('/api-docs')->assertStatus(200);
        $this->get('/api-docs/index.html')->assertStatus(200);
    }

    public function test_swagger_devuelve_404_cuando_esta_deshabilitado(): void
    {
        config(['l5-swagger.enabled' => false]);

        $this->get('/api/docs')->assertStatus(404);
        $this->get('/api/documentation')->assertStatus(404);
        $this->get('/api-docs')->assertStatus(404);
        $this->get('/api-docs/index.html')->assertStatus(404);
    }

    public function test_swagger_devuelve_404_en_produccion(): void
    {
        config(['l5-swagger.enabled' => true]);
        $this->app->detectEnvironment(static fn (): string => 'production');

        $this->get('/api/docs')->assertStatus(404);
        $this->get('/api/documentation')->assertStatus(404);
        $this->get('/api-docs')->assertStatus(404);
        $this->get('/api-docs/index.html')->assertStatus(404);
    }
}
