<?php

namespace Tests\Unit;

use App\Support\TramitaNet\ValidadorArchivoTramitaNet;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ValidadorArchivoTramitaNetTest extends TestCase
{
    public function test_rechaza_php_disfrazado_de_pdf(): void
    {
        $archivo = UploadedFile::fake()->createWithContent(
            'documento.pdf',
            '<?php echo "TRAMITAPWN"; ?>'
        );

        $this->expectException(ValidationException::class);

        ValidadorArchivoTramitaNet::validar(
            $archivo,
            'pdf',
            5
        );
    }

    public function test_rechaza_extension_no_permitida(): void
    {
        $archivo = UploadedFile::fake()->createWithContent(
            'archivo.php',
            '<?php echo "test"; ?>'
        );

        $this->expectException(ValidationException::class);

        ValidadorArchivoTramitaNet::validar(
            $archivo,
            'pdf,jpg,png',
            5
        );
    }

    public function test_rechaza_pdf_con_contenido_invalido(): void
    {
        $archivo = UploadedFile::fake()->createWithContent(
            'documento.pdf',
            'Este no es un PDF'
        );

        $this->expectException(ValidationException::class);

        ValidadorArchivoTramitaNet::validar(
            $archivo,
            'pdf',
            5
        );
    }

    public function test_acepta_pdf_valido(): void
    {
        $contenido = "%PDF-1.4\n"
            . "1 0 obj\n"
            . "<< /Type /Catalog >>\n"
            . "endobj\n"
            . "%%EOF";

        $archivo = UploadedFile::fake()->createWithContent(
            'documento.pdf',
            $contenido
        );

        ValidadorArchivoTramitaNet::validar(
            $archivo,
            'pdf',
            5
        );

        $this->assertTrue(true);
    }

    public function test_acepta_imagen_jpg_valida(): void
    {
        $imagen = imagecreatetruecolor(10, 10);

        ob_start();
        imagejpeg($imagen);
        $contenido = ob_get_clean();

        imagedestroy($imagen);

        $archivo = UploadedFile::fake()->createWithContent(
            'fotografia.jpg',
            $contenido
        );

        ValidadorArchivoTramitaNet::validar(
            $archivo,
            'jpg,jpeg,png',
            5
        );

        $this->assertTrue(true);
    }

    
    public function test_acepta_certificado_cer_valido(): void
    {
        $key = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);

        $this->assertNotFalse($key);

        $csr = openssl_csr_new([
            'commonName' => 'TramitaNet Test',
        ], $key);

        $this->assertNotFalse($csr);

        $cert = openssl_csr_sign($csr, null, $key, 1);

        $this->assertNotFalse($cert);

        $contenido = '';

        $this->assertTrue(
            openssl_x509_export($cert, $contenido)
        );

        $archivo = UploadedFile::fake()->createWithContent(
            'certificado.cer',
            $contenido
        );

        ValidadorArchivoTramitaNet::validar(
            $archivo,
            'cer',
            5
        );
    }


    public function test_rechaza_php_disfrazado_de_key(): void
    {
        $archivo = UploadedFile::fake()->createWithContent(
            'llave.key',
            '<?php echo "TRAMITAPWN"; ?>'
        );

        $this->expectException(ValidationException::class);

        ValidadorArchivoTramitaNet::validar(
            $archivo,
            'key',
            5
        );
    }

    public function test_rechaza_archivo_que_supera_el_tamano_maximo(): void
    {
        $archivo = UploadedFile::fake()->createWithContent(
            'documento.pdf',
            str_repeat('A', 2 * 1024 * 1024)
        );

        $this->expectException(ValidationException::class);

        ValidadorArchivoTramitaNet::validar(
            $archivo,
            'pdf',
            1
        );
    }

    public function test_rechaza_certificado_cer_invalido(): void
    {
        $archivo = UploadedFile::fake()->createWithContent(
            'certificado.cer',
            'Esto no es un certificado digital'
        );

        $this->expectException(ValidationException::class);

        ValidadorArchivoTramitaNet::validar(
            $archivo,
            'cer',
            5
        );
    }
}
