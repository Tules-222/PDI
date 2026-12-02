<?php

$controllers['mis_emprendimientos_get_mis_emprendimientos'] = function ($request, $response) use ($renderer, $loginUrl, $renderError, $ownedContentService) {
  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', $loginUrl('/mis-emprendimientos'))->withStatus(303);
  }

  $result = $ownedContentService->storesForUser((int) $user['id']);
  if ($result['outcome'] === 'error') {
    return $renderError($response, 500, 'No se pudieron cargar tus emprendimientos.');
  }
  if ($result['outcome'] !== 'loaded') {
    error_log('Resultado inesperado al cargar tus emprendimientos.');
    return $renderError($response, 500, 'No se pudieron cargar tus emprendimientos.');
  }

  return view($renderer, $response, '/emprendimientos/index.php', [
    'emprendimientos' => $result['stores'],
  ]);
};

