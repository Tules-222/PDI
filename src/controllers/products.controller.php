<?php

$controllers['products_post_productos_id_oferta'] = function ($request, $response, array $args) use ($loginUrl, $productWorkflowService) {
  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', $loginUrl('/mis-productos'))->withStatus(303);
  }

  $id = filter_var($args['id'] ?? null, FILTER_VALIDATE_INT);
  $data = $request->getParsedBody() ?? [];
  $outcome = $productWorkflowService->offer(
    $id === false ? 0 : (int) $id,
    (int) $user['id'],
    (string) ($data['accion'] ?? 'proponer'),
    $data
  );
  $_SESSION['flash'] = match ($outcome['code']) {
    'invalid_request' => 'La solicitud de oferta no es válida.',
    'deactivated' => 'La oferta se desactivó.',
    'nothing_to_deactivate' => 'No encontramos una oferta activa para desactivar.',
    'invalid_price_or_period' => 'Ingresá un precio y un período de vigencia válidos.',
    'invalid_period' => 'La oferta debe comenzar en el futuro y finalizar después de su inicio.',
    'invalid_offer' => 'Solo podés proponer ofertas menores al precio regular para productos aprobados de emprendimientos activos.',
    'proposed' => 'La oferta quedó pendiente de aprobación administrativa.',
    default => 'No se pudo guardar la propuesta de oferta.',
  };
  return $response->withHeader('Location', '/mis-productos')->withStatus(303);
};

$controllers['products_get_productos'] = static fn($_request, $response) => $response->withHeader('Location', '/')->withStatus(301);

$controllers['products_get_productos_create'] = function ($request, $response) use ($renderer, $loginUrl, $renderError, $productWorkflowService) {
  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', $loginUrl('/productos/create'))->withStatus(303);
  }

  try {
    return view($renderer, $response, '/productos/create/create.php', [
      'emprendimientos' => $productWorkflowService->activeStores((int) $user['id']),
    ]);
  } catch (Throwable $exception) {
    error_log($exception->getMessage());
    return $renderError($response, 500, 'No se pudieron cargar tus emprendimientos.');
  }
};

$controllers['products_get_productos_id_editar'] = function ($request, $response, array $args) use ($renderer, $renderError, $productWorkflowService) {
  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', '/usuarios/login')->withStatus(303);
  }

  try {
    $outcome = $productWorkflowService->editForm((int) $args['id'], (int) $user['id']);
    if ($outcome['code'] === 'not_found') {
      return $renderError($response, 404, 'No encontramos ese producto entre tus publicaciones.');
    }
    if ($outcome['code'] !== 'success') {
      error_log('Resultado inesperado al cargar el formulario del producto.');
      return $renderError($response, 500, 'No se pudo cargar el producto.');
    }

    return view($renderer, $response, '/productos/update/update.php', [
      'producto' => $outcome['product'],
      'categorias' => productCategories(),
      'emprendimientos' => $outcome['stores'],
    ]);
  } catch (Throwable $exception) {
    error_log($exception->getMessage());
    return $renderError($response, 500, 'No se pudo cargar el producto.');
  }
};

$controllers['products_get_productos_id'] = function ($_request, $response, array $args) use ($renderer, $renderError, $productWorkflowService) {
  try {
    $currentUser = currentUser();
    $outcome = $productWorkflowService->productDetails(
      (int) $args['id'],
      $currentUser === null ? null : (int) $currentUser['id']
    );
    if ($outcome['code'] === 'not_found') {
      return $renderError($response, 404, 'No encontramos ese producto.');
    }
    if ($outcome['code'] !== 'success') {
      error_log('Resultado inesperado al cargar el producto.');
      return $renderError($response, 500, 'No se pudo cargar el producto.');
    }
    $product = $outcome['product'];

    return view($renderer, $response, '/productos/show.php', [
      'producto' => $product,
      'categorias' => productCategories(),
      'isFavorite' => $outcome['isFavorite'],
      'pageTitle' => (string) $product['nombre'] . ' | Emprendi',
      'metaDescription' => mb_substr((string) $product['descripcion'], 0, 160),
      'ogImage' => $product['imagenes'][0]['url'] ?? null,
    ]);
  } catch (Throwable $exception) {
    error_log($exception->getMessage());
    return $renderError($response, 500, 'No se pudo cargar el producto.');
  }
};

$controllers['products_get_favoritos'] = function ($_request, $response) use ($renderer, $loginUrl, $renderError, $productWorkflowService) {
  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', $loginUrl('/favoritos'))->withStatus(303);
  }

  try {
    return view($renderer, $response, '/productos/favoritos.php', [
      'productos' => $productWorkflowService->favorites((int) $user['id']),
      'categorias' => productCategories(),
    ]);
  } catch (Throwable $exception) {
    error_log($exception->getMessage());
    return $renderError($response, 500, 'No se pudieron cargar tus favoritos.');
  }
};

$controllers['products_post_productos_id_reportar'] = function ($request, $response, array $args) use ($renderError, $loginUrl, $productWorkflowService) {

  $user = currentUser();
  $id = filter_var($args['id'] ?? null, FILTER_VALIDATE_INT);
  $data = $request->getParsedBody() ?? [];
  $reason = (string) ($data['motivo'] ?? '');
  $detail = trim((string) ($data['detalle'] ?? ''));
  $validId = $id !== false && $id > 0;
  $outcome = $productWorkflowService->report(
    $validId ? (int) $id : 0,
    $user === null ? null : (int) $user['id'],
    $reason,
    $detail
  );

  if ($outcome['code'] === 'invalid') {
    $_SESSION['flash'] = 'Elegí un motivo válido y explicalo en al menos 10 caracteres.';
    return $response->withHeader('Location', '/productos/' . max(1, (int) $id) . '#reportar')->withStatus(303);
  }
  if ($outcome['code'] === 'login_required') {
    return $response->withHeader('Location', $loginUrl('/productos/' . (int) $id))->withStatus(303);
  }
  if ($outcome['code'] === 'not_found') {
    return $renderError($response, 404, 'No encontramos ese producto.');
  }
  if ($outcome['code'] === 'duplicate') {
    $_SESSION['flash'] = 'Ya enviaste un reporte de esta publicación; el equipo lo revisará.';
    return $response->withHeader('Location', '/productos/' . $id)->withStatus(303);
  }
  if ($outcome['code'] === 'success') {
    $_SESSION['flash'] = 'Gracias por avisarnos. El equipo revisará esta publicación.';
    return $response->withHeader('Location', '/productos/' . $id)->withStatus(303);
  }

  return $renderError($response, 500, 'No se pudo enviar el reporte.');
};

$controllers['products_post_productos_id_favorito'] = function ($request, $response, array $args) use ($loginUrl, $renderError, $productWorkflowService) {

  $user = currentUser();
  $id = filter_var($args['id'] ?? null, FILTER_VALIDATE_INT);
  $data = $request->getParsedBody() ?? [];
  $returnTo = safeReturnPath($data['return_to'] ?? ($id !== false && $id > 0 ? '/productos/' . $id : '/'));
  if ($user === null) {
    return $response->withHeader('Location', $loginUrl($returnTo))->withStatus(303);
  }
  if ($id === false || $id < 1) {
    return $renderError($response, 404, 'No encontramos ese producto.');
  }

  try {
    $outcome = $productWorkflowService->toggleFavorite((int) $id, (int) $user['id']);
    if ($outcome['code'] === 'not_found') {
      return $renderError($response, 404, 'No encontramos ese producto.');
    }
    if ($outcome['code'] === 'error') {
      return $renderError($response, 500, 'No se pudo actualizar tu lista de favoritos.');
    }
    if (!in_array($outcome['code'], ['added', 'removed'], true)) {
      error_log('Resultado inesperado al actualizar la lista de favoritos.');
      return $renderError($response, 500, 'No se pudo actualizar tu lista de favoritos.');
    }
    $_SESSION['flash'] = $outcome['code'] === 'added'
      ? 'Producto guardado en tus favoritos.'
      : 'Producto quitado de tus favoritos.';
    return $response->withHeader('Location', $returnTo)->withStatus(303);
  } catch (Throwable $exception) {
    error_log($exception->getMessage());
    return $renderError($response, 500, 'No se pudo actualizar tu lista de favoritos.');
  }
};

$controllers['products_post_productos'] = function ($request, $response) use ($renderer, $loginUrl, $renderError, $productWorkflowService) {

  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', $loginUrl('/productos/create'))->withStatus(303);
  }
  $data = $request->getParsedBody() ?? [];
  $product = [
    'nombre' => trim((string) ($data['nombre'] ?? '')),
    'precio' => trim((string) ($data['precio'] ?? '')),
    'descripcion' => trim((string) ($data['descripcion'] ?? '')),
    'categoria' => trim((string) ($data['categoria'] ?? '')),
    'condicion' => trim((string) ($data['condicion'] ?? '')),
    'unidad' => trim((string) ($data['unidad'] ?? '')),
    'cantidad_minima' => trim((string) ($data['cantidad_minima'] ?? '')),
    'stock' => trim((string) ($data['stock'] ?? '')),
  ];
  $storeId = filter_var($data['emprendimiento_id'] ?? null, FILTER_VALIDATE_INT);
  $outcome = $productWorkflowService->createProduct(
    (int) $user['id'],
    $product,
    $storeId === false ? false : (int) $storeId,
    ($data['producto_real'] ?? '') === '1',
    $request->getUploadedFiles()['imagenes'] ?? []
  );
  if ($outcome['code'] === 'stores_error') {
    return $renderError($response, 500, 'No se pudieron cargar tus emprendimientos.');
  }
  if ($outcome['code'] === 'success') {
    $_SESSION['flash'] = 'Tu producto se envió y quedó pendiente de revisión antes de aparecer en el catálogo.';
    return $response->withHeader('Location', '/mis-productos')->withStatus(303);
  }

  $error = match ($outcome['code']) {
    'invalid_product' => 'Revisá los datos: usá un nombre de al menos 3 caracteres, una descripción de 30 caracteres y 4 palabras como mínimo, un precio mayor a cero, una categoría válida y confirmá que es un producto real.',
    'invalid_store_id' => 'Elegí un emprendimiento activo para publicar el producto.',
    'store_unavailable' => 'El emprendimiento seleccionado no está disponible.',
    'duplicate' => 'Ya tenés un producto con ese nombre. Editá la publicación existente en lugar de duplicarla.',
    'image_error' => $outcome['error'],
    'limit' => 'Alcanzaste el límite de publicaciones (5 por hora y 20 por día). Volvé a intentarlo más tarde.',
    'runtime_error' => 'No se pudieron procesar las imágenes o guardar el producto.',
    default => 'No se pudo guardar el producto. Intentá nuevamente más tarde.',
  };
  $status = match ($outcome['code']) {
    'invalid_product', 'invalid_store_id', 'store_unavailable', 'image_error' => 422,
    'duplicate' => 409,
    'limit' => 429,
    default => 500,
  };
  if ($outcome['code'] === 'save_error') {
    $error = 'No se pudo guardar el producto. Intentá nuevamente más tarde.';
  }
  $viewData = [
    'error' => $error,
    'producto' => $outcome['product'] ?? $product,
    'categorias' => productCategories(),
    'emprendimientos' => $outcome['stores'] ?? [],
  ];
  if ($outcome['code'] !== 'invalid_store_id') {
    $viewData['emprendimientoId'] = $storeId === false ? '' : $storeId;
  }

  return view($renderer, $response->withStatus($status), '/productos/create/create.php', $viewData);
};

$controllers['products_post_productos_id_actualizar'] = function ($request, $response, array $args) use ($renderer, $renderError, $productWorkflowService) {

  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', '/usuarios/login')->withStatus(303);
  }
  $data = $request->getParsedBody() ?? [];
  $product = [
    'nombre' => trim((string) ($data['nombre'] ?? '')),
    'precio' => trim((string) ($data['precio'] ?? '')),
    'descripcion' => trim((string) ($data['descripcion'] ?? '')),
    'categoria' => trim((string) ($data['categoria'] ?? '')),
    'condicion' => trim((string) ($data['condicion'] ?? '')),
    'unidad' => trim((string) ($data['unidad'] ?? '')),
    'cantidad_minima' => trim((string) ($data['cantidad_minima'] ?? '')),
    'stock' => trim((string) ($data['stock'] ?? '')),
  ];
  $id = (int) $args['id'];
  $storeId = filter_var($data['emprendimiento_id'] ?? null, FILTER_VALIDATE_INT);
  $outcome = $productWorkflowService->updateProduct(
    $id,
    (int) $user['id'],
    $product,
    $storeId === false ? false : (int) $storeId,
    ($data['producto_real'] ?? '') === '1',
    $request->getUploadedFiles()['imagenes'] ?? [],
    $data['eliminar_imagenes'] ?? []
  );
  if ($outcome['code'] === 'stores_error') {
    return $renderError($response, 500, 'No se pudieron cargar tus emprendimientos.');
  }
  if ($outcome['code'] === 'not_found') {
    return $response->withHeader('Location', '/mis-productos')->withStatus(303);
  }
  if ($outcome['code'] === 'success') {
    $_SESSION['flash'] = 'Los cambios se guardaron y el producto quedó pendiente de revisión.';
    return $response->withHeader('Location', '/mis-productos')->withStatus(303);
  }

  $error = match ($outcome['code']) {
    'invalid_product' => 'Revisá los datos: usá un nombre de al menos 3 caracteres, una descripción de 30 caracteres y 4 palabras como mínimo, un precio mayor a cero, una categoría válida y confirmá que es un producto real.',
    'invalid_store_id' => 'Elegí un emprendimiento activo para el producto.',
    'invalid_store' => 'El emprendimiento seleccionado no está disponible.',
    'store_unavailable' => 'El emprendimiento seleccionado dejó de estar disponible.',
    'duplicate' => 'Ya tenés un producto con ese nombre en este emprendimiento.',
    'no_images' => 'El producto debe conservar o tener al menos una imagen.',
    'image_error' => $outcome['error'],
    'runtime_error' => 'No se pudieron procesar las imágenes o actualizar el producto.',
    default => 'No se pudo actualizar el producto.',
  };
  $status = match ($outcome['code']) {
    'invalid_product', 'invalid_store_id', 'invalid_store', 'store_unavailable', 'no_images', 'image_error' => 422,
    'duplicate' => 409,
    default => 500,
  };
  if ($outcome['code'] === 'save_error') {
    $error = 'No se pudo actualizar el producto.';
  }

  $viewData = [
    'error' => $error,
    'producto' => $outcome['product'] ?? [...$product, 'id' => $id],
    'categorias' => productCategories(),
    'emprendimientos' => $outcome['stores'] ?? [],
  ];
  if ($outcome['code'] === 'invalid_product') {
    $viewData['emprendimientoId'] = $storeId === false ? '' : $storeId;
  } elseif (in_array($outcome['code'], ['store_unavailable', 'duplicate'], true)) {
    $viewData['emprendimientoId'] = $storeId;
  }

  return view($renderer, $response->withStatus($status), '/productos/update/update.php', $viewData);
};

$controllers['products_post_productos_id_eliminar'] = function ($request, $response, array $args) use ($renderError, $productWorkflowService) {

  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', '/usuarios/login')->withStatus(303);
  }
  $outcome = $productWorkflowService->deleteProduct((int) $args['id'], (int) $user['id']);
  if ($outcome['code'] === 'error') {
    return $renderError($response, 500, 'No se pudo eliminar el producto.');
  }
  if (!in_array($outcome['code'], ['success', 'not_found'], true)) {
    error_log('Resultado inesperado al eliminar el producto.');
    return $renderError($response, 500, 'No se pudo eliminar el producto.');
  }
  $_SESSION['flash'] = $outcome['code'] === 'success'
    ? 'El producto se eliminó correctamente.'
    : 'No encontramos ese producto entre tus publicaciones.';

  return $response->withHeader('Location', '/mis-productos')->withStatus(303);
};
