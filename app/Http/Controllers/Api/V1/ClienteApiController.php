<?php

namespace App\Http\Controllers\Api\V1;

use App\Cliente;
use App\Http\Controllers\ClienteController;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ClienteApiController extends ApiController
{
    public function index(Request $request)
    {
        if ($deny = $this->exigir($this->user(), 'clientes', 'open')) {
            return $deny;
        }

        $inner = Request::create('/cliente/buscar', 'GET', [
            'q' => $request->input('q', ''),
            'limit' => $request->input('limit', 30),
            'ciudad' => $request->input('ciudad', 0),
        ]);

        $response = app(ClienteController::class)->buscar($inner);
        $rows = $response->getData(true);

        return $this->ok([
            'clientes' => collect($rows)->map(function ($c) {
                return $this->mapCliente((array) $c);
            })->values(),
        ]);
    }

    public function show($id)
    {
        if ($deny = $this->exigir($this->user(), 'clientes', 'open')) {
            return $deny;
        }

        $cliente = Cliente::where('CLIENTES_cod', $id)->first();
        if (!$cliente) {
            return $this->fail('Cliente no encontrado.', 404);
        }

        return $this->ok(['cliente' => $this->desdeModelo($cliente)]);
    }

    public function store(Request $request)
    {
        if ($deny = $this->exigir($this->user(), 'clientes', 'add')) {
            return $deny;
        }

        $inner = Request::create('/cliente', 'POST', [
            'cliente' => $this->entrada($request),
        ]);

        try {
            return $this->traducir(app(ClienteController::class)->store($inner));
        } catch (ValidationException $e) {
            return $this->validacion($e);
        }
    }

    public function update($id, Request $request)
    {
        if ($deny = $this->exigir($this->user(), 'clientes', 'edit')) {
            return $deny;
        }

        $data = $this->entrada($request);
        $data['id'] = (int) $id;
        $inner = Request::create('/cliente/' . $id, 'POST', [
            'cliente' => $data,
        ]);

        try {
            return $this->traducir(app(ClienteController::class)->update($inner));
        } catch (ValidationException $e) {
            return $this->validacion($e);
        }
    }

    public function foto($id, Request $request)
    {
        if ($deny = $this->exigir($this->user(), 'clientes', 'add')) {
            return $deny;
        }

        $request->merge(['id_cliente' => (int) $id]);
        try {
            return $this->traducir(app(ClienteController::class)->subirFotoDocumento($request));
        } catch (ValidationException $e) {
            return $this->validacion($e);
        }
    }

    private function validacion(ValidationException $e)
    {
        return $this->fail($e->validator->errors()->first(), 422, [
            'errors' => $e->errors(),
        ]);
    }

    private function entrada(Request $request)
    {
        $doc = trim((string) $request->input('documento', $request->input('doc', '')));

        return [
            'nombre' => $request->input('nombre'),
            'doc' => $doc,
            'direccion' => $request->input('direccion', ''),
            'telefono' => $request->input('telefono', ''),
            'celular' => $request->input('celular', ''),
            'correo' => $request->input('correo', ''),
            'idciudad' => $request->input('ciudad_id', 1),
            'latitud' => $request->input('latitud'),
            'longitud' => $request->input('longitud'),
            'ubicacion_url' => $request->input('ubicacion_url'),
            'celfamiliar' => $request->input('referente', ''),
            'ocupacion' => $request->input('ocupacion', ''),
            'reflaboral' => $request->input('referencia_laboral', ''),
        ];
    }

    private function traducir($response)
    {
        if (!$response instanceof \Illuminate\Http\JsonResponse) {
            return $this->ok(['resultado' => $response]);
        }

        $body = $response->getData(true);
        if (!isset($body['ok'])) {
            $body['ok'] = $response->getStatusCode() < 400;
        }
        if (isset($body['id']) && !isset($body['cliente_id'])) {
            $body['cliente_id'] = (int) $body['id'];
        }

        return response()->json($body, $response->getStatusCode());
    }

    private function mapCliente(array $c)
    {
        return [
            'id' => (int) (isset($c['CLIENTES_cod']) ? $c['CLIENTES_cod'] : $c['clientes_cod']),
            'nombre' => isset($c['cliente_nombre']) ? $c['cliente_nombre'] : null,
            'documento' => isset($c['cliente_ci']) ? $c['cliente_ci'] : null,
            'ruc' => isset($c['cliente_ruc']) ? $c['cliente_ruc'] : null,
            'direccion' => isset($c['cliente_direccion']) ? $c['cliente_direccion'] : null,
            'telefono' => isset($c['cliente_telef']) ? $c['cliente_telef'] : null,
            'celular' => isset($c['cliente_cel']) ? $c['cliente_cel'] : null,
            'correo' => isset($c['cliente_correo']) ? $c['cliente_correo'] : null,
            'ciudad_id' => isset($c['CIUDAD_cod']) ? (int) $c['CIUDAD_cod'] : null,
            'ciudad' => isset($c['ciudad_nombre']) ? $c['ciudad_nombre'] : null,
            'latitud' => isset($c['cliente_latitud']) ? $c['cliente_latitud'] : null,
            'longitud' => isset($c['cliente_longitud']) ? $c['cliente_longitud'] : null,
            'tiene_gps' => !empty($c['tiene_gps']),
            'gps_url' => isset($c['gps_url']) ? $c['gps_url'] : null,
            'foto_frente' => isset($c['foto_frente_url']) ? $c['foto_frente_url'] : null,
            'foto_dorso' => isset($c['foto_dorso_url']) ? $c['foto_dorso_url'] : null,
            'referente' => isset($c['cliente_referente_nombre']) ? $c['cliente_referente_nombre'] : null,
            'ocupacion' => isset($c['cliente_profesion']) ? $c['cliente_profesion'] : null,
            'referencia_laboral' => isset($c['cliente_referencia_laboral']) ? $c['cliente_referencia_laboral'] : null,
        ];
    }

    private function desdeModelo(Cliente $cliente)
    {
        return $this->mapCliente([
            'CLIENTES_cod' => $cliente->CLIENTES_cod,
            'cliente_nombre' => $cliente->cliente_nombre,
            'cliente_ci' => $cliente->cliente_ci,
            'cliente_ruc' => $cliente->cliente_ruc,
            'cliente_direccion' => $cliente->cliente_direccion,
            'cliente_telef' => $cliente->cliente_telef,
            'cliente_cel' => $cliente->cliente_cel,
            'cliente_correo' => $cliente->cliente_correo,
            'CIUDAD_cod' => $cliente->CIUDAD_cod,
            'cliente_latitud' => $cliente->cliente_latitud,
            'cliente_longitud' => $cliente->cliente_longitud,
            'tiene_gps' => !empty($cliente->cliente_latitud) && !empty($cliente->cliente_longitud),
            'gps_url' => (!empty($cliente->cliente_latitud) && !empty($cliente->cliente_longitud))
                ? 'https://www.google.com/maps?q=' . $cliente->cliente_latitud . ',' . $cliente->cliente_longitud
                : $cliente->cliente_ubicacion_url,
            'cliente_referente_nombre' => $cliente->cliente_referente_nombre,
            'cliente_profesion' => $cliente->cliente_profesion,
            'cliente_referencia_laboral' => $cliente->cliente_referencia_laboral,
        ]);
    }
}
