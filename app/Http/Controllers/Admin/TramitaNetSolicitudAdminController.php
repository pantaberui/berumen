<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SolicitudServicio;
use Illuminate\Http\Request;
use App\Models\HistorialEstatusSolicitud;
use App\Models\SolicitudServicioNota;
use App\Models\SolicitudServicioDato;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Crypt;
use App\Services\TramitaNet\ProximaAccionService;
use App\Models\SolicitudServicioDocumento;
use App\Support\TramitaNet\EstadosSolicitud;
use App\Support\TramitaNet\ValidadorArchivoTramitaNet;
use App\Services\TramitaNet\CambioEstadoService;
use App\Models\SolicitudServicioPago;
use App\Services\TramitaNet\PagoService;
use App\Models\SolicitudVista;



class TramitaNetSolicitudAdminController extends Controller
{
    public function index(Request $request)
    {

        $query = SolicitudServicio::with([
            'servicio.institucion',
            'modalidad',
            'datos',
        ]);

        if ($request->filled('buscar')) {
            $buscar = trim($request->buscar);
            $query->where(function ($q) use ($buscar) {
                $q->where('folio', 'like', "%{$buscar}%")
                ->orWhereHas('datos', function ($q2) use ($buscar) {
                        $q2->where('valor', 'like', "%{$buscar}%");
                });
            });

        }

        if ($request->filled('estatus')) {
            $query->where('estatus', $request->estatus);
        }

        $estatuses = EstadosSolicitud::labels();

        $solicitudes = $query
            ->latest()
            ->paginate(15)
            ->withQueryString();

        $conteos = [
            'solicitado' => SolicitudServicio::where('estatus', 'solicitado')->count(),
            'esperando_pago' => SolicitudServicio::where('estatus', 'esperando_pago')->count(),
            'pago_confirmado' => SolicitudServicio::where('estatus', 'pago_confirmado')->count(),
            'en_gestion' => SolicitudServicio::where('estatus', 'en_gestion')->count(),
            'entregado' => SolicitudServicio::where('estatus', 'entregado')->count(),
        ];

        $solicitudesNuevas = SolicitudServicio::query()
            ->whereNotIn('id', function ($query) {
                $query->select('solicitud_servicio_id')
                    ->from('solicitudes_vistas')
                    ->where('user_id', auth()->id());
            })
            ->count();

        $solicitudes->getCollection()->transform(function ($solicitud) {
            $solicitud->pagoVencido = false;
            $solicitud->horasSinPago = 0;

            if (
                $solicitud->estatus === 'esperando_pago' &&
                $solicitud->created_at &&
                $solicitud->created_at->lt(now()->subHours(72)) &&
                !$solicitud->pagos()
                    ->where('estatus', 'validado')
                    ->exists()
            ) {
                $solicitud->pagoVencido = true;

                $horasTotales = $solicitud->created_at->diffInHours(now());

                $dias = intdiv($horasTotales, 24);
                $horas = $horasTotales % 24;

                $solicitud->tiempoSinPago = match (true) {
                    $dias > 0 && $horas > 0 => "{$dias} " . ($dias === 1 ? 'día' : 'días') . " y {$horas} " . ($horas === 1 ? 'hora' : 'horas'),
                    $dias > 0 => "{$dias} " . ($dias === 1 ? 'día' : 'días'),
                    default => "{$horas} " . ($horas === 1 ? 'hora' : 'horas'),
                };
            }

            return $solicitud;
        });

        return view('admin.tramitanet.solicitudes.index', compact(
            'solicitudes',
            'estatuses',
            'conteos',
            'solicitudesNuevas'
        ));
    }

    public function show(SolicitudServicio $solicitud)
    {
        $solicitud->load([
            'servicio.institucion',
            'modalidad',
            'datos.catalogoCampo',
            'historial',
            'notas',
            'documentosGenerados',
            'ultimoPago',
        ]);

        SolicitudVista::firstOrCreate([
            'solicitud_servicio_id' => $solicitud->id,
            'user_id' => auth()->id(),
        ]);

        $ultimoPago = $solicitud->ultimoPago;

        $estatuses = EstadosSolicitud::labels();

        $datosAgrupados = $solicitud->datos
            ->groupBy(fn ($dato) => $dato->catalogoCampo->grupo_expediente ?? 'datos');

        $proximaAccion = ProximaAccionService::obtener($solicitud);

        return view('admin.tramitanet.solicitudes.show', compact(
            'solicitud',
            'datosAgrupados',
            'estatuses',
            'proximaAccion',
            'ultimoPago'
        ));
    }

    public function actualizarEstatus(Request $request, SolicitudServicio $solicitud)
    {
        $request->validate([
            'estatus' => 'required|in:solicitado,esperando_pago,pago_en_revision,pago_confirmado,en_gestion,informacion_requerida,entregado,cancelado,rechazado',
            'observacion' => 'nullable|string|max:1000',
        ]);

        try {
            CambioEstadoService::ejecutar(
                solicitud: $solicitud,
                nuevoEstado: $request->estatus,
                observacion: $request->observacion,
                userId: auth()->id(),
                tipoNota: 'estatus'
            );
        } catch (\InvalidArgumentException $e) {
            return back()->with('info', $e->getMessage());
        }

        return back()->with('success', 'Estatus actualizado correctamente.');
    }

    public function guardarNota(Request $request, SolicitudServicio $solicitud)
    {
        $request->validate([
            'nota' => 'required|string|max:2000',
            'tipo' => 'nullable|string|max:50',
            'visible_cliente' => 'nullable|boolean',
        ]);

        SolicitudServicioNota::create([
            'solicitud_servicio_id' => $solicitud->id,
            'user_id' => auth()->id(),
            'nota' => $request->nota,
            'tipo' => $request->tipo ?? 'nota',
            'visible_cliente' => $request->boolean('visible_cliente'),
        ]);

        return back()->with('success', 'Nota agregada correctamente.');
    }


    public function descargarDocumento(SolicitudServicio $solicitud, SolicitudServicioDato $dato)
    {
        abort_unless($dato->solicitud_servicio_id === $solicitud->id, 404);
        abort_unless($dato->es_archivo && $dato->ruta_archivo, 404);

        $ruta = $dato->ruta_archivo;

        abort_unless(
            is_string($ruta) &&
            $ruta !== '' &&
            !str_contains($ruta, '..') &&
            !str_contains($ruta, '\\'),
            404,
            'Ruta de archivo no válida.'
        );

        if (str_starts_with($ruta, 'private:')) {
            $disco = 'local';
            $ruta = substr($ruta, strlen('private:'));
        } else {
            $disco = 'public';
        }

        abort_unless(
            Storage::disk($disco)->exists($ruta),
            404,
            'Archivo no encontrado.'
        );

        return Storage::disk($disco)->download(
            $ruta,
            basename($dato->nombre_original_archivo),
            [
                'X-Content-Type-Options' => 'nosniff',
            ]
        );
    }




    public function verPassword(SolicitudServicio $solicitud, SolicitudServicioDato $dato)
    {
        abort_unless($dato->solicitud_servicio_id === $solicitud->id, 404);
        abort_unless($dato->tipo_campo === 'password', 404);
        abort_unless(!empty($dato->valor), 404);

        SolicitudServicioNota::create([
            'solicitud_servicio_id' => $solicitud->id,
            'user_id' => auth()->id(),
            'tipo' => 'credencial',
            'nota' => 'Se consultó una credencial protegida del expediente.',
            'visible_cliente' => false,
        ]);

        return response()->json([
            'password' => Crypt::decryptString($dato->valor),
        ]);
    }

    public function subirDocumentoGenerado(Request $request, SolicitudServicio $solicitud)
    {
        $request->validate([
            'titulo' => 'required|string|max:255',
            'tipo' => 'required|string|max:50',
            'documento' => 'required|file',
            'visible_cliente' => 'nullable|boolean',
            'marcar_entregado' => 'nullable|boolean',
        ]);

        try {
            ValidadorArchivoTramitaNet::validar(
                archivo: $request->file('documento'),
                accept: 'pdf,jpg,jpeg,png',
                tamanoMaximoMb: 10
            );
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()
                ->withErrors([
                    'documento' => $e->validator->errors()->first('archivo'),
                ])
                ->withInput();
        }

        $archivo = $request->file('documento');

        $ruta = $archivo->store(
            "tramitanet/documentos-generados/{$solicitud->folio}",
            'local'
        );

        $ruta = 'private:' . $ruta;

        SolicitudServicioDocumento::create([
            'solicitud_servicio_id' => $solicitud->id,
            'user_id' => auth()->id(),
            'tipo' => $request->tipo,
            'titulo' => $request->titulo,
            'ruta_archivo' => $ruta,
            'nombre_original_archivo' => $archivo->getClientOriginalName(),
            'mime_type' => $archivo->getMimeType(),
            'tamano_archivo' => $archivo->getSize(),
            'visible_cliente' => $request->boolean('visible_cliente'),
        ]);

        // Registrar en bitácora
        SolicitudServicioNota::create([
            'solicitud_servicio_id' => $solicitud->id,
            'user_id' => auth()->id(),
            'tipo' => 'documento',
            'nota' => 'Se agregó un documento generado al expediente.',
            'visible_cliente' => false,
        ]);

        if ($request->boolean('marcar_entregado')) {
        try {
            CambioEstadoService::ejecutar(
                solicitud: $solicitud,
                nuevoEstado: EstadosSolicitud::ENTREGADO,
                observacion: 'Trámite concluido y documento entregado al ciudadano.',
                userId: auth()->id(),
                tipoNota: 'entrega'
            );
        } catch (\InvalidArgumentException $e) {
            return back()
                ->withInput()
                ->with('info', $e->getMessage());
        }
    }

        return back()->with('success', 'Documento generado agregado correctamente.');
    }

    public function validarPago(SolicitudServicioPago $pago)
    {
        try {
            PagoService::validarPago($pago);
        } catch (\RuntimeException $e) {
            return back()->with('info', $e->getMessage());
        }

        return back()->with(
            'success',
            'Pago validado correctamente.'
        );
    }

    public function rechazarPago(
        Request $request,
        SolicitudServicioPago $pago
    ) {
        $request->validate([
            'observacion' => 'required|string|max:1000',
        ]);

        try {
            PagoService::rechazarPago(
                $pago,
                $request->observacion
            );
        } catch (\RuntimeException $e) {
            return back()->with('info', $e->getMessage());
        }

        return back()->with(
            'success',
            'El comprobante fue rechazado.'
        );
    }


    public function verPago(SolicitudServicioPago $pago)
    {
        $ruta = $pago->ruta_archivo;

        abort_unless(
            is_string($ruta) &&
            $ruta !== '' &&
            !str_contains($ruta, '..') &&
            !str_contains($ruta, '\\'),
            404,
            'Ruta de archivo no válida.'
        );

        if (str_starts_with($ruta, 'private:')) {
            $disco = 'local';
            $ruta = substr($ruta, strlen('private:'));
        } else {
            $disco = 'public';
        }

        abort_unless(
            Storage::disk($disco)->exists($ruta),
            404,
            'Archivo no encontrado.'
        );

        return Storage::disk($disco)->response(
            $ruta,
            basename($pago->nombre_original_archivo),
            [
                'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => "default-src 'none'; sandbox",
            ],
            'inline'
        );
    }

    public function descargarPago(SolicitudServicioPago $pago)
    {
        $ruta = $pago->ruta_archivo;

        abort_unless(
            is_string($ruta) &&
            $ruta !== '' &&
            !str_contains($ruta, '..') &&
            !str_contains($ruta, '\\'),
            404,
            'Ruta de archivo no válida.'
        );

        if (str_starts_with($ruta, 'private:')) {
            $disco = 'local';
            $ruta = substr($ruta, strlen('private:'));
        } else {
            $disco = 'public';
        }

        abort_unless(
            Storage::disk($disco)->exists($ruta),
            404,
            'Archivo no encontrado.'
        );

        return Storage::disk($disco)->download(
            $ruta,
            basename($pago->nombre_original_archivo),
            [
                'X-Content-Type-Options' => 'nosniff',
            ]
        );
    }


}
