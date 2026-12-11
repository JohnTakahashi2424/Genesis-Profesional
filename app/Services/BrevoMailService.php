<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use App\Mail\CodigoRecuperacionMail;

class BrevoMailService
{
    /**
     * Enviar código de recuperación utilizando la API REST de Brevo (HTTPS - Puerto 443)
     * o fallback a SMTP.
     * 
     * En servidores en la nube como Render (plan gratuito), los puertos SMTP (25, 465, 587)
     * están bloqueados a nivel de firewall para prevenir spam, provocando timeouts de 60s
     * y el consecuente error 504 Gateway Timeout en Netlify.
     * La API REST funciona por HTTPS estándar (puerto 443) y envía en menos de 500 ms.
     */
    public static function enviarCodigoRecuperacion(string $correoDestino, string $nombreDestino, string $codigo): array
    {
        return self::enviarCodigoVerificacion($correoDestino, $nombreDestino, $codigo, 'recuperacion');
    }

    /**
     * Envía un código de verificación de un solo uso por propósito ('registro' o 'recuperacion').
     * En entorno local nunca envía correos a direcciones reales: registra el correo en el log.
     */
    public static function enviarCodigoVerificacion(
        string $correoDestino,
        string $nombreDestino,
        string $codigo,
        string $proposito = 'recuperacion'
    ): array {
        if (app()->isLocal()) {
            try {
                Mail::mailer('log')
                    ->to($correoDestino, $nombreDestino)
                    ->send(new CodigoRecuperacionMail($codigo, $nombreDestino));

                Log::info('Código de verificación registrado en log local', [
                    'destinatario' => $correoDestino,
                    'proposito' => $proposito,
                ]);

                return [
                    'exito' => true,
                    'metodo' => 'log',
                ];
            } catch (\Throwable $e) {
                Log::error('Error al escribir código de verificación en log local: ' . $e->getMessage());

                return [
                    'exito' => false,
                    'metodo' => 'log',
                    'mensaje' => $e->getMessage(),
                ];
            }
        }

        $apiKey = config('services.brevo.api_key');
        $asunto = "Código de verificación: {$codigo} - Génesis Profesional";

        // 1. MÉTODO RECOMENDADO: API REST de Brevo vía HTTPS (Puerto 443)
        if (!empty($apiKey)) {
            try {
                $remitenteEmail = config('mail.from.address');
                $remitenteNombre = config('mail.from.name');

                $htmlContent = view('emails.codigo_recuperacion', [
                    'codigo' => $codigo,
                    'nombres' => $nombreDestino,
                ])->render();

                $response = Http::timeout(6)
                    ->withHeaders([
                        'accept' => 'application/json',
                        'api-key' => $apiKey,
                        'content-type' => 'application/json',
                    ])
                    ->post('https://api.brevo.com/v3/smtp/email', [
                        'sender' => [
                            'name' => $remitenteNombre,
                            'email' => $remitenteEmail,
                        ],
                        'to' => [
                            [
                                'email' => $correoDestino,
                                'name' => $nombreDestino,
                            ]
                        ],
                        'subject' => $asunto,
                        'htmlContent' => $htmlContent,
                    ]);

                if ($response->successful()) {
                    Log::info('Código de verificación enviado vía API REST de Brevo (HTTPS)', [
                        'destinatario' => $correoDestino,
                        'proposito' => $proposito,
                        'messageId' => $response->json('messageId')
                    ]);

                    return [
                        'exito'  => true,
                        'metodo' => 'api_rest',
                    ];
                }

                Log::error('Fallo al enviar correo vía API REST de Brevo', [
                    'status' => $response->status(),
                    'body' => $response->body()
                ]);
            } catch (\Throwable $e) {
                Log::error('Excepción al conectar con API REST de Brevo: ' . $e->getMessage());
            }
        }

        // 2. MÉTODO SMTP (con timeout corto de 5s para nunca provocar 504)
        try {
            Mail::to($correoDestino, $nombreDestino)
                ->send(new CodigoRecuperacionMail($codigo, $nombreDestino));

            Log::info('Código de verificación enviado por SMTP', [
                'destinatario' => $correoDestino,
                'proposito' => $proposito,
            ]);

            return [
                'exito'  => true,
                'metodo' => 'smtp',
            ];
        } catch (\Throwable $e) {
            Log::error('Error al enviar código de verificación por SMTP: ' . $e->getMessage(), [
                'destinatario' => $correoDestino,
                'proposito' => $proposito,
            ]);

            return [
                'exito'   => false,
                'metodo'  => 'smtp',
                'mensaje' => $e->getMessage(),
            ];
        }
    }
}
