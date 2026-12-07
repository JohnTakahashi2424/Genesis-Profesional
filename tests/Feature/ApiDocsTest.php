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
}
