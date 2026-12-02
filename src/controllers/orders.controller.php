<?php

$controllers['orders_get_compras_checkout'] = function ($_request, $response) use ($orderService, $renderer, $loginUrl, $renderError) {
  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', $loginUrl('/carrito'))->withStatus(303);
  }

  $result = $orderService->checkout((int) $user['id']);
  if ($result['outcome'] === 'empty') {
    $_SESSION['flash'] = 'Agregá productos al carrito y completá tus datos de envío antes de continuar.';
    return $response->withHeader('Location', '/carrito')->withStatus(303);
  }
  if ($result['outcome'] === 'error') {
    error_log($result['exception']->getMessage());
    return $renderError($response, 500, 'No se pudo preparar el pedido.');
  }
  if ($result['outcome'] !== 'ready') {
    error_log('Resultado inesperado al preparar el pedido.');
    return $renderError($response, 500, 'No se pudo preparar el pedido.');
  }

  return view($renderer, $response, '/compras/checkout.php', $result['data']);
};

$controllers['orders_post_compras_confirmar'] = function ($request, $response) use ($orderService) {
  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', '/usuarios/login')->withStatus(303);
  }

  $result = $orderService->create((int) $user['id'], $request->getParsedBody() ?? []);
  if ($result['outcome'] === 'invalid_destination') {
    $_SESSION['flash'] = 'Completá todos los datos de envío con valores válidos.';
    return $response->withHeader('Location', '/compras/checkout')->withStatus(303);
  }
  if ($result['outcome'] === 'empty_cart') {
    $_SESSION['flash'] = 'Tu carrito está vacío.';
    return $response->withHeader('Location', '/carrito')->withStatus(303);
  }
  if ($result['outcome'] === 'unavailable_items') {
    $_SESSION['flash'] = 'Quitá del carrito los productos sin stock confirmado, propios o que ya no están disponibles.';
    return $response->withHeader('Location', '/carrito')->withStatus(303);
  }
  if ($result['outcome'] === 'error') {
    error_log($result['exception']->getMessage());
    $_SESSION['flash'] = 'No se pudo confirmar el pedido. Tu carrito sigue guardado.';
    return $response->withHeader('Location', '/carrito')->withStatus(303);
  }
  if ($result['outcome'] !== 'created') {
    error_log('Resultado inesperado al confirmar el pedido.');
    $_SESSION['flash'] = 'No se pudo confirmar el pedido. Tu carrito sigue guardado.';
    return $response->withHeader('Location', '/carrito')->withStatus(303);
  }

  $_SESSION['flash'] = 'Pedido registrado. El vendedor debe cotizar el envío; todavía no se realizó ningún pago.';
  return $response->withHeader('Location', '/mis-compras')->withStatus(303);
};

$controllers['orders_get_mis_compras'] = function ($_request, $response) use ($orderService, $renderer, $loginUrl, $renderError) {
  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', $loginUrl('/mis-compras'))->withStatus(303);
  }

  $result = $orderService->purchases((int) $user['id']);
  if ($result['outcome'] === 'error') {
    error_log($result['exception']->getMessage());
    return $renderError($response, 500, 'No se pudo cargar tu historial de compras.');
  }
  if ($result['outcome'] !== 'ready') {
    error_log('Resultado inesperado al cargar el historial de compras.');
    return $renderError($response, 500, 'No se pudo cargar tu historial de compras.');
  }

  return view($renderer, $response, '/compras/index.php', [
    'compras' => $result['purchases'],
  ]);
};

$controllers['orders_post_compras_items_id_resena'] = function ($request, $response, array $args) use ($orderService) {
  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', '/usuarios/login')->withStatus(303);
  }

  $result = $orderService->review(
    (int) $user['id'],
    (int) $args['id'],
    $request->getParsedBody() ?? []
  );
  if ($result['outcome'] === 'invalid_review') {
    $_SESSION['flash'] = 'La opinión debe incluir una puntuación y un comentario de entre 10 y 1000 caracteres.';
  } elseif ($result['outcome'] === 'not_eligible') {
    $_SESSION['flash'] = 'Solo podés opinar sobre productos de pedidos entregados.';
  } elseif ($result['outcome'] === 'created') {
    $_SESSION['flash'] = 'Gracias. Tu opinión verificada quedó publicada.';
  } elseif ($result['outcome'] === 'duplicate') {
    $_SESSION['flash'] = 'Ya dejaste una opinión para este producto de ese pedido.';
  } elseif ($result['outcome'] === 'error') {
    error_log($result['exception']->getMessage());
    $_SESSION['flash'] = 'No se pudo guardar la opinión. Intentá nuevamente más tarde.';
  } else {
    error_log('Resultado inesperado al guardar la opinión.');
    $_SESSION['flash'] = 'No se pudo guardar la opinión. Intentá nuevamente más tarde.';
  }

  return $response->withHeader('Location', '/mis-compras')->withStatus(303);
};

$controllers['orders_get_ventas'] = function ($request, $response) use ($orderService, $renderer, $loginUrl, $renderError) {
  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', $loginUrl('/ventas'))->withStatus(303);
  }

  $result = $orderService->sales((int) $user['id']);
  if ($result['outcome'] === 'error') {
    error_log($result['exception']->getMessage());
    return $renderError($response, 500, 'No se pudieron cargar tus ventas.');
  }
  if ($result['outcome'] !== 'ready') {
    error_log('Resultado inesperado al cargar las ventas.');
    return $renderError($response, 500, 'No se pudieron cargar tus ventas.');
  }

  return view($renderer, $response, '/ventas/index.php', [
    'ventas' => $result['sales'],
    'paymentConfigured' => $result['paymentConfigured'],
  ]);
};

$controllers['orders_post_ventas_id_cotizar_envio'] = function ($request, $response, array $args) use ($orderService) {
  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', '/usuarios/login')->withStatus(303);
  }

  $data = $request->getParsedBody() ?? [];
  $result = $orderService->quoteShipping(
    (int) $user['id'],
    (int) $args['id'],
    $data['envio_costo'] ?? ''
  );
  if ($result['outcome'] === 'invalid_cost') {
    $_SESSION['flash'] = 'Ingresá una cotización de envío válida en pesos.';
  } elseif ($result['outcome'] === 'not_found') {
    $_SESSION['flash'] = 'No encontramos un pedido pendiente de cotización para tu cuenta.';
  } elseif ($result['outcome'] === 'quoted') {
    $_SESSION['flash'] = 'Cotización registrada. El comprador podrá pagar cuando Mercado Pago esté configurado.';
  } elseif ($result['outcome'] === 'error') {
    error_log($result['exception']->getMessage());
    $_SESSION['flash'] = 'No se pudo guardar la cotización del envío.';
  } else {
    error_log('Resultado inesperado al guardar la cotización del envío.');
    $_SESSION['flash'] = 'No se pudo guardar la cotización del envío.';
  }

  return $response->withHeader('Location', '/ventas')->withStatus(303);
};

$controllers['orders_post_ventas_id_estado'] = function ($request, $response, array $args) use ($orderService) {
  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', '/usuarios/login')->withStatus(303);
  }

  $data = $request->getParsedBody() ?? [];
  $result = $orderService->updateSellerOrder(
    (int) $user['id'],
    (int) $args['id'],
    $data['estado'] ?? '',
    $data['tracking'] ?? ''
  );
  if ($result['outcome'] === 'not_found') {
    $_SESSION['flash'] = 'No encontramos ese pedido entre tus ventas.';
  } elseif ($result['outcome'] === 'invalid_state') {
    $_SESSION['flash'] = 'Ese cambio de estado no está permitido para el pedido.';
  } elseif ($result['outcome'] === 'updated') {
    $_SESSION['flash'] = 'Estado del pedido actualizado.';
  } elseif ($result['outcome'] === 'error') {
    error_log($result['exception']->getMessage());
    $_SESSION['flash'] = 'No se pudo actualizar el estado del pedido.';
  } else {
    error_log('Resultado inesperado al actualizar el estado del pedido.');
    $_SESSION['flash'] = 'No se pudo actualizar el estado del pedido.';
  }

  return $response->withHeader('Location', '/ventas')->withStatus(303);
};

$controllers['orders_post_compras_id_pagar'] = function ($request, $response, array $args) use ($orderService, $renderError) {
  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', '/usuarios/login')->withStatus(303);
  }

  $result = $orderService->startPayment((int) $user['id'], (int) $args['id']);
  if ($result['outcome'] === 'disabled') {
    $_SESSION['flash'] = 'Los pagos están deshabilitados: faltan credenciales de Mercado Pago o una URL HTTPS pública.';
    return $response->withHeader('Location', '/mis-compras')->withStatus(303);
  }
  if ($result['outcome'] === 'not_ready') {
    $_SESSION['flash'] = 'El pedido todavía no está listo para pagar.';
    return $response->withHeader('Location', '/mis-compras')->withStatus(303);
  }
  if ($result['outcome'] === 'redirect') {
    return $response->withHeader('Location', $result['url'])->withStatus(303);
  }

  if ($result['outcome'] === 'error') {
    error_log($result['exception']->getMessage());
    return $renderError($response, 502, 'No se pudo iniciar el pago. No se realizó ningún cobro; intentá nuevamente más tarde.');
  }
  error_log('Resultado inesperado al iniciar el pago.');
  return $renderError($response, 500, 'No se pudo iniciar el pago.');
};
