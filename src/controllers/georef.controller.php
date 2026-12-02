<?php

$controllers['georef_get_georef_provincias'] = function ($request, $response) {
  try {
    $result = georefGet('provincias', ['campos' => 'id,nombre', 'max' => 30]);
    $response->getBody()->write(json_encode(
      ['provincias' => $result['provincias'] ?? []],
      JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE
    ));
    return $response->withHeader('Content-Type', 'application/json; charset=UTF-8')
      ->withHeader('Cache-Control', 'public, max-age=86400');
  } catch (GeorefServiceException $exception) {
    error_log($exception->getMessage());
    $response->getBody()->write('{"error":"No se pudo consultar el servicio de direcciones."}');
    return $response->withStatus(503)->withHeader('Content-Type', 'application/json; charset=UTF-8');
  }
};

$controllers['georef_get_georef_localidades'] = function ($request, $response) {
  $query = $request->getQueryParams();
  $province = trim((string) ($query['provincia'] ?? ''));
  $term = mb_substr(trim((string) ($query['q'] ?? '')), 0, 100);
  if ($province === '' || mb_strlen($term) < 2) {
    $response->getBody()->write('{"error":"Elegí una provincia y escribí al menos dos letras."}');
    return $response->withStatus(422)->withHeader('Content-Type', 'application/json; charset=UTF-8');
  }

  try {
    $result = georefGet('localidades', [
      'provincia' => $province,
      'nombre' => $term,
      'campos' => 'id,nombre,provincia',
      'max' => 20,
    ]);
    $response->getBody()->write(json_encode(
      ['localidades' => $result['localidades'] ?? []],
      JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE
    ));
    return $response->withHeader('Content-Type', 'application/json; charset=UTF-8')
      ->withHeader('Cache-Control', 'public, max-age=300');
  } catch (GeorefServiceException $exception) {
    error_log($exception->getMessage());
    $response->getBody()->write('{"error":"No se pudo consultar el servicio de direcciones."}');
    return $response->withStatus(503)->withHeader('Content-Type', 'application/json; charset=UTF-8');
  }
};

