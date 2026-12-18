<?php

namespace App\Support\TramitaNet;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ValidadorArchivoTramitaNet
{
    /**
     * Valida un archivo según los formatos permitidos
     * para el campo del catálogo.
     */
    public static function validar(
        UploadedFile $archivo,
        string $accept,
        float $tamanoMaximoMb
    ): void {
        if (!$archivo->isValid()) {
            throw ValidationException::withMessages([
                'archivo' => 'El archivo no se recibió correctamente.',
            ]);
        }

        $extension = strtolower($archivo->getClientOriginalExtension());

        $permitidas = collect(explode(',', $accept))
            ->map(fn ($ext) => ltrim(strtolower(trim($ext)), '.'))
            ->filter()
            ->values()
            ->all();

        $permitidasSeguras = ['pdf', 'jpg', 'jpeg', 'png', 'cer', 'key'];

        if (
            !$permitidas ||
            array_diff($permitidas, $permitidasSeguras) ||
            !in_array($extension, $permitidas, true)
        ) {
            throw ValidationException::withMessages([
                'archivo' => 'El formato del archivo no está permitido.',
            ]);
        }

        $maximoKb = (int) ceil($tamanoMaximoMb * 1024);

        $resultado = Validator::make(
            ['archivo' => $archivo],
            ['archivo' => ['required', 'file', "max:{$maximoKb}"]]
        );

        if ($resultado->fails()) {
            throw ValidationException::withMessages([
                'archivo' => 'El archivo supera el tamaño máximo permitido.',
            ]);
        }

        $rutaTemporal = $archivo->getRealPath();

        if (!$rutaTemporal || !is_file($rutaTemporal)) {
            throw ValidationException::withMessages([
                'archivo' => 'No fue posible verificar el archivo.',
            ]);
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($rutaTemporal);

        switch ($extension) {
            case 'pdf':
                if ($mime !== 'application/pdf') {
                    self::rechazar();
                }

                $contenido = file_get_contents($rutaTemporal, false, null, 0, 5);

                if ($contenido !== '%PDF-') {
                    self::rechazar();
                }
                break;

            case 'jpg':
            case 'jpeg':
                if ($mime !== 'image/jpeg' || @getimagesize($rutaTemporal) === false) {
                    self::rechazar();
                }
                break;

            case 'png':
                if ($mime !== 'image/png' || @getimagesize($rutaTemporal) === false) {
                    self::rechazar();
                }
                break;

            
            case 'cer':
                $contenido = file_get_contents($rutaTemporal);

                if ($contenido === false || $contenido === '') {
                    self::rechazar();
                }

                // Los certificados del SAT pueden estar en formato PEM o DER.
                if (!str_contains($contenido, '-----BEGIN CERTIFICATE-----')) {
                    $contenido = "-----BEGIN CERTIFICATE-----\n"
                        . chunk_split(base64_encode($contenido), 64, "\n")
                        . "-----END CERTIFICATE-----\n";
                }

                $certificado = @openssl_x509_read($contenido);

                if ($certificado === false) {
                    self::rechazar();
                }

                unset($certificado);
                break;


            case 'key':
                // Las llaves privadas del SAT pueden estar cifradas.
                // No se descifran ni se ejecutan.
                $contenidoInicial = file_get_contents(
                    $rutaTemporal,
                    false,
                    null,
                    0,
                    1024
                );

                if (
                    $contenidoInicial === false ||
                    $contenidoInicial === '' ||
                    filesize($rutaTemporal) === 0
                ) {
                    self::rechazar();
                }

                // Rechazar contenido que claramente sea código o HTML.
                if (
                    preg_match('/<\?php|<\?=|<html|<!doctype\s+html/i', $contenidoInicial) ||
                    $mime === 'text/html' ||
                    $mime === 'application/x-httpd-php'
                ) {
                    self::rechazar();
                }

                break;
        }
    }

    private static function rechazar(): never
    {
        throw ValidationException::withMessages([
            'archivo' => 'El contenido del archivo no corresponde al formato permitido.',
        ]);
    }
}
