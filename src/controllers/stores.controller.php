<?php

$controllers['stores_get_emprendimientos'] = function ($request, $response) use ($renderer, $renderError, $storeWorkflowService) {
  $queryParams = $request->getQueryParams();
  $result = $storeWorkflowService->search(
    (string) ($queryParams['q'] ?? ''),
    (string) ($queryParams['rubro'] ?? '')
  );
  if ($result['status'] === 'invalid_category') {
    return $renderError($response, 422, 'El rubro seleccionado no es válido.');
  }
  if ($result['status'] === 'error') {
    error_log($result['exception']->getMessage());
    return $renderError($response, 500, 'No se pudieron buscar emprendimientos.');
  }
  if ($result['status'] !== 'ok') {
    error_log('Resultado inesperado al buscar emprendimientos.');
    return $renderError($response, 500, 'No se pudieron buscar emprendimientos.');
  }
  try {
    return view($renderer, $response, '/emprendimientos/search.php', [
      'emprendimientos' => $result['stores'],
      'search' => $result['search'],
      'category' => $result['category'],
      'categories' => $result['categories'],
    ]);
  } catch (Throwable $exception) {
    error_log($exception->getMessage());
    return $renderError($response, 500, 'No se pudieron buscar emprendimientos.');
  }
};

$controllers['stores_get_emprendimientos_crear'] = function ($request, $response) use ($renderer, $loginUrl) {
  if (currentUser() === null) {
    return $response->withHeader('Location', $loginUrl('/emprendimientos/crear'))->withStatus(303);
  }

  return view($renderer, $response, '/emprendimientos/form.php');
};

$controllers['stores_post_emprendimientos'] = function ($request, $response) use ($renderer, $loginUrl, $renderError, $storeWorkflowService) {
  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', $loginUrl('/emprendimientos/crear'))->withStatus(303);
  }

  $data = $request->getParsedBody() ?? [];
  $uploads = $request->getUploadedFiles();
  $result = $storeWorkflowService->create(
    (int) $user['id'],
    is_array($data) ? $data : [],
    $uploads['logo'] ?? null,
    $uploads['banner'] ?? null
  );
  if ($result['status'] === 'invalid') {
    return view($renderer, $response->withStatus(422), '/emprendimientos/form.php', [
      'emprendimiento' => $result['store'],
      'error' => 'Completá un nombre válido, revisá los límites de longitud y elegí colores válidos.',
    ]);
  }
  if ($result['status'] === 'invalid_upload') {
    return view($renderer, $response->withStatus(422), '/emprendimientos/form.php', [
      'emprendimiento' => $result['store'],
      'error' => $result['message'],
    ]);
  }
  if ($result['status'] === 'duplicate') {
    return view($renderer, $response->withStatus(409), '/emprendimientos/form.php', [
      'emprendimiento' => $result['store'],
      'error' => 'Ya tenés un emprendimiento con ese nombre.',
    ]);
  }
  if ($result['status'] === 'error') {
    error_log($result['exception']->getMessage());
    return view($renderer, $response->withStatus(500), '/emprendimientos/form.php', [
      'emprendimiento' => $result['store'],
      'error' => 'No se pudo crear el emprendimiento.',
    ]);
  }
  if ($result['status'] !== 'created') {
    error_log('Resultado inesperado al crear el emprendimiento.');
    return $renderError($response, 500, 'No se pudo crear el emprendimiento.');
  }

  $_SESSION['flash'] = 'El emprendimiento se creó correctamente.';
  return $response->withHeader('Location', '/mis-emprendimientos')->withStatus(303);
};

$controllers['stores_get_emprendimientos_id_editar'] = function ($request, $response, array $args) use ($renderer, $renderError, $loginUrl, $storeWorkflowService) {
  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', $loginUrl('/emprendimientos/' . rawurlencode((string) $args['id']) . '/editar'))->withStatus(303);
  }

  $result = $storeWorkflowService->ownedStore((int) $args['id'], (int) $user['id']);
  if ($result['status'] === 'missing') {
    return $renderError($response, 404, 'No encontramos ese emprendimiento.');
  }
  if ($result['status'] === 'error') {
    error_log($result['exception']->getMessage());
    return $renderError($response, 500, 'No se pudo cargar el emprendimiento.');
  }
  if ($result['status'] !== 'ok') {
    error_log('Resultado inesperado al cargar el emprendimiento.');
    return $renderError($response, 500, 'No se pudo cargar el emprendimiento.');
  }

  return view($renderer, $response, '/emprendimientos/form.php', [
    'emprendimiento' => $result['store'],
    'editing' => true,
  ]);
};

$controllers['stores_post_emprendimientos_id_actualizar'] = function ($request, $response, array $args) use ($renderer, $loginUrl, $renderError, $storeWorkflowService) {

  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', $loginUrl('/emprendimientos/' . rawurlencode((string) $args['id']) . '/editar'))->withStatus(303);
  }

  $data = $request->getParsedBody() ?? [];
  $uploads = $request->getUploadedFiles();
  $result = $storeWorkflowService->update(
    $args['id'] ?? '',
    (int) $user['id'],
    is_array($data) ? $data : [],
    $uploads['logo'] ?? null,
    $uploads['banner'] ?? null,
    is_array($data) ? ($data['eliminar_logo'] ?? '') : '',
    is_array($data) ? ($data['eliminar_banner'] ?? '') : ''
  );
  if ($result['status'] === 'invalid') {
    return view($renderer, $response->withStatus(422), '/emprendimientos/form.php', [
      'emprendimiento' => $result['store'],
      'editing' => true,
      'error' => 'Completá un nombre válido, revisá los límites de longitud y elegí colores válidos.',
    ]);
  }
  if ($result['status'] === 'missing') {
    return $renderError($response, 404, 'No encontramos ese emprendimiento.');
  }
  if ($result['status'] === 'invalid_upload') {
    return view($renderer, $response->withStatus(422), '/emprendimientos/form.php', [
      'emprendimiento' => $result['store'],
      'editing' => true,
      'error' => $result['message'],
    ]);
  }
  if ($result['status'] === 'duplicate') {
    return view($renderer, $response->withStatus(409), '/emprendimientos/form.php', [
      'emprendimiento' => $result['store'],
      'editing' => true,
      'error' => 'Ya tenés un emprendimiento con ese nombre.',
    ]);
  }
  if ($result['status'] === 'error') {
    error_log($result['exception']->getMessage());
    return view($renderer, $response->withStatus(500), '/emprendimientos/form.php', [
      'emprendimiento' => $result['store'],
      'editing' => true,
      'error' => 'No se pudo actualizar el emprendimiento.',
    ]);
  }
  if ($result['status'] !== 'updated') {
    error_log('Resultado inesperado al actualizar el emprendimiento.');
    return $renderError($response, 500, 'No se pudo actualizar el emprendimiento.');
  }

  $_SESSION['flash'] = $result['changed']
    ? 'El emprendimiento se actualizó correctamente.'
    : 'No encontramos ese emprendimiento o no había cambios.';
  return $response->withHeader('Location', '/mis-emprendimientos')->withStatus(303);
};

$controllers['stores_post_emprendimientos_id_estado'] = function ($request, $response, array $args) use ($loginUrl, $storeWorkflowService) {
  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', $loginUrl('/mis-emprendimientos'))->withStatus(303);
  }

  $data = $request->getParsedBody() ?? [];
  $state = is_array($data) ? (string) ($data['estado'] ?? '') : '';
  $result = $storeWorkflowService->setState((int) ($args['id'] ?? 0), (int) $user['id'], $state);
  if ($result['status'] === 'invalid') {
    $_SESSION['flash'] = 'El estado solicitado no es válido.';
    return $response->withHeader('Location', '/mis-emprendimientos')->withStatus(303);
  }
  if ($result['status'] === 'error') {
    error_log($result['exception']->getMessage());
    $_SESSION['flash'] = 'No se pudo actualizar el estado del emprendimiento.';
    return $response->withHeader('Location', '/mis-emprendimientos')->withStatus(303);
  }
  if ($result['status'] !== 'ok') {
    error_log('Resultado inesperado al actualizar el estado del emprendimiento.');
    $_SESSION['flash'] = 'No se pudo actualizar el estado del emprendimiento.';
    return $response->withHeader('Location', '/mis-emprendimientos')->withStatus(303);
  }

  $_SESSION['flash'] = $result['changed']
    ? ($state === 'activo' ? 'El emprendimiento volvió a estar activo.' : 'El emprendimiento quedó pausado.')
    : 'No encontramos ese emprendimiento.';
  return $response->withHeader('Location', '/mis-emprendimientos')->withStatus(303);
};

$controllers['stores_get_emprendimientos_seguidos'] = function ($_request, $response) use ($renderer, $loginUrl, $renderError, $storeWorkflowService) {
  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', $loginUrl('/emprendimientos/seguidos'))->withStatus(303);
  }

  $result = $storeWorkflowService->followedBy((int) $user['id']);
  if ($result['status'] === 'error') {
    error_log($result['exception']->getMessage());
    return $renderError($response, 500, 'No se pudieron cargar los emprendimientos que seguís.');
  }
  if ($result['status'] !== 'ok') {
    error_log('Resultado inesperado al cargar los emprendimientos que seguís.');
    return $renderError($response, 500, 'No se pudieron cargar los emprendimientos que seguís.');
  }
  return view($renderer, $response, '/emprendimientos/seguidos.php', [
    'emprendimientos' => $result['stores'],
  ]);
};

$controllers['stores_post_emprendimientos_id_seguir'] = function ($request, $response, array $args) use ($loginUrl, $storeWorkflowService) {
  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', $loginUrl('/emprendimientos'))->withStatus(303);
  }

  $data = $request->getParsedBody() ?? [];
  $action = is_array($data) ? (string) ($data['accion'] ?? '') : '';
  $result = $storeWorkflowService->follow(
    $args['id'] ?? '',
    (int) $user['id'],
    $action
  );
  if ($result['status'] === 'invalid_id') {
    return $response->withHeader('Location', '/emprendimientos')->withStatus(303);
  }
  $storeId = $result['store_id'];
  if ($result['status'] === 'invalid_action') {
    $_SESSION['flash'] = 'La acción solicitada no es válida.';
    return $response->withHeader('Location', '/emprendimientos/' . $storeId)->withStatus(303);
  }
  if ($result['status'] === 'missing') {
    $_SESSION['flash'] = 'No encontramos ese emprendimiento.';
    return $response->withHeader('Location', '/emprendimientos')->withStatus(303);
  }
  if ($result['status'] === 'self') {
    $_SESSION['flash'] = 'No podés seguir tu propio emprendimiento.';
    return $response->withHeader('Location', '/emprendimientos/' . $storeId)->withStatus(303);
  }
  if ($result['status'] === 'followed') {
    $_SESSION['flash'] = 'Ahora seguís este emprendimiento.';
  } elseif ($result['status'] === 'already_following') {
    $_SESSION['flash'] = 'Ya seguís este emprendimiento.';
  } elseif ($result['status'] === 'unfollowed') {
    $_SESSION['flash'] = 'Dejaste de seguir este emprendimiento.';
  } elseif ($result['status'] === 'error') {
    error_log($result['exception']->getMessage());
    $_SESSION['flash'] = 'No se pudo actualizar el seguimiento.';
  } else {
    error_log('Resultado inesperado al actualizar el seguimiento.');
    $_SESSION['flash'] = 'No se pudo actualizar el seguimiento.';
  }

  return $response->withHeader('Location', '/emprendimientos/' . $storeId)->withStatus(303);
};

$controllers['stores_get_emprendimientos_id'] = function ($_request, $response, array $args) use ($renderer, $renderError, $storeWorkflowService) {
  $user = currentUser();
  $result = $storeWorkflowService->profile(
    $args['id'] ?? '',
    $user === null ? null : (int) $user['id']
  );
  if ($result['status'] === 'missing') {
    return $renderError($response, 404, 'No encontramos ese emprendimiento.');
  }
  if ($result['status'] === 'error') {
    error_log($result['exception']->getMessage());
    return $renderError($response, 500, 'No se pudo cargar el emprendimiento.');
  }
  if ($result['status'] !== 'ok') {
    error_log('Resultado inesperado al cargar el emprendimiento.');
    return $renderError($response, 500, 'No se pudo cargar el emprendimiento.');
  }

  $store = $result['store'];
  return view($renderer, $response, '/vendedores/show.php', [
    'seller' => [
      'id' => $store['id'],
      'usuario_id' => $store['usuario_id'],
      'nombre' => $store['nombre'],
      'rubro' => $store['rubro'],
      'localidad' => $store['localidad'],
      'provincia' => $store['provincia'],
      'descripcion_vendedor' => $store['descripcion'],
      'logo_path' => $store['logo_path'],
      'banner_path' => $store['banner_path'],
      'color_primario' => $store['color_primario'],
      'color_secundario' => $store['color_secundario'],
    ],
    'sellerProducts' => $result['products'],
    'favoriteProductIds' => $result['favoriteProductIds'],
    'sellerRating' => $result['sellerRating'],
    'followerCount' => $result['followerCount'],
    'isFollowing' => $result['isFollowing'],
    'pageTitle' => (string) $store['nombre'] . ' | Emprendi',
  ]);
};
