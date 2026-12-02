<?php

$controllers['vendors_get_vendedores_id'] = function ($_request, $response, array $args) use ($renderError, $vendorService) {
  $result = $vendorService->findActiveStoreForUser($args['id'] ?? null);
  if ($result['outcome'] === 'error') {
    return $renderError($response, 500, 'No se pudo cargar el perfil del vendedor.');
  }

  if ($result['outcome'] !== 'found') {
    return $renderError($response, 404, 'No encontramos ese vendedor.');
  }

  return $response
    ->withHeader('Location', '/emprendimientos/' . $result['storeId'])
    ->withStatus(301);
};

