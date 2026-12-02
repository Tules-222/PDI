<?php

$controllers['mis_productos_get_mis_productos'] = function ($request, $response) use ($renderer, $loginUrl, $renderError, $ownedContentService) {
  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', $loginUrl('/mis-productos'))->withStatus(303);
  }

  $result = $ownedContentService->productsForUser((int) $user['id']);
  if ($result['outcome'] === 'error') {
    return $renderError($response, 500, 'No se pudieron cargar tus productos.');
  }
  if ($result['outcome'] !== 'loaded') {
    error_log('Resultado inesperado al cargar tus productos.');
    return $renderError($response, 500, 'No se pudieron cargar tus productos.');
  }

  return view($renderer, $response, '/productos/mis-productos.php', [
    'productos' => $result['products'],
    'categorias' => productCategories(),
  ]);
};

