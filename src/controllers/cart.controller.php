<?php

$controllers['cart_post_carrito_agregar'] = function ($request, $response) use ($loginUrl, $renderError, $cartService) {
  $data = $request->getParsedBody() ?? [];
  $productId = filter_var($data['producto_id'] ?? null, FILTER_VALIDATE_INT);
  $user = currentUser();
  if ($user === null) {
    $returnTo = $productId !== false && $productId > 0 ? '/productos/' . $productId : '/carrito';
    return $response->withHeader('Location', $loginUrl($returnTo))->withStatus(303);
  }

  $outcome = $cartService->add((int) $user['id'], $data['producto_id'] ?? null, $data['cantidad'] ?? 1);
  if ($outcome === 'error') {
    return $renderError($response, 500, 'No se pudo agregar el producto al carrito.');
  }
  if ($outcome === 'invalid') {
    $_SESSION['flash'] = 'Elegí un producto y una cantidad válida.';
    return $response->withHeader('Location', '/')->withStatus(303);
  }
  if ($outcome === 'unavailable') {
    $_SESSION['flash'] = 'Ese producto ya no está disponible.';
    return $response->withHeader('Location', '/')->withStatus(303);
  }
  if ($outcome === 'own_product') {
    $_SESSION['flash'] = 'No podés comprar tus propias publicaciones.';
    return $response->withHeader('Location', '/productos/' . $productId)->withStatus(303);
  }
  if ($outcome === 'stock_unconfirmed') {
    $_SESSION['flash'] = 'El vendedor debe confirmar el stock antes de habilitar pedidos.';
    return $response->withHeader('Location', '/productos/' . $productId)->withStatus(303);
  }
  if ($outcome === 'quantity_unavailable') {
    $_SESSION['flash'] = 'La cantidad debe respetar el mínimo de compra y el stock confirmado.';
    return $response->withHeader('Location', '/productos/' . $productId)->withStatus(303);
  }
  if ($outcome !== 'added') {
    error_log('Resultado inesperado al agregar un producto al carrito.');
    return $renderError($response, 500, 'No se pudo agregar el producto al carrito.');
  }

  $_SESSION['flash'] = 'Producto agregado a tu carrito.';
  return $response->withHeader('Location', '/carrito')->withStatus(303);
};

$controllers['cart_get_carrito'] = function ($_request, $response) use ($renderer, $loginUrl, $renderError, $cartService) {
  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', $loginUrl('/carrito'))->withStatus(303);
  }

  $result = $cartService->contents((int) $user['id']);
  if ($result['outcome'] === 'error') {
    return $renderError($response, 500, 'No se pudo cargar tu carrito.');
  }
  if ($result['outcome'] !== 'ready') {
    error_log('Resultado inesperado al cargar el carrito.');
    return $renderError($response, 500, 'No se pudo cargar tu carrito.');
  }
  return view($renderer, $response, '/carrito/index.php', $result['data']);
};

$controllers['cart_post_carrito_id_cantidad'] = function ($request, $response, array $args) use ($cartService) {
  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', '/usuarios/login')->withStatus(303);
  }

  $data = $request->getParsedBody() ?? [];
  $itemId = (int) $args['id'];
  $outcome = $cartService->update($itemId, (int) $user['id'], $data['cantidad'] ?? null);
  if ($outcome === 'invalid_quantity') {
    $_SESSION['flash'] = 'La cantidad debe estar entre 1 y 1.000.000.';
  } elseif ($outcome === 'unavailable') {
    $_SESSION['flash'] = 'La cantidad debe respetar la compra mínima y el stock disponible.';
  } elseif ($outcome === 'error') {
    $_SESSION['flash'] = 'No se pudo actualizar la cantidad del producto.';
  } elseif ($outcome !== 'updated') {
    error_log('Resultado inesperado al actualizar la cantidad del carrito.');
    $_SESSION['flash'] = 'No se pudo actualizar la cantidad del producto.';
  }

  return $response->withHeader('Location', '/carrito')->withStatus(303);
};

$controllers['cart_post_carrito_id_eliminar'] = function ($request, $response, array $args) use ($cartService, $renderError) {
  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', '/usuarios/login')->withStatus(303);
  }

  $result = $cartService->remove((int) $args['id'], (int) $user['id']);
  if ($result === 'error') {
    return $renderError($response, 500, 'No se pudo eliminar el producto del carrito.');
  }
  if ($result !== 'removed') {
    error_log('Resultado inesperado al eliminar un producto del carrito.');
    return $renderError($response, 500, 'No se pudo eliminar el producto del carrito.');
  }
  return $response->withHeader('Location', '/carrito')->withStatus(303);
};
