<?php

$controllers['conversations_get_conversaciones'] = function ($_request, $response) use ($renderer, $loginUrl, $renderError, $conversationService) {
  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', $loginUrl('/conversaciones'))->withStatus(303);
  }

  try {
    return view($renderer, $response, '/conversaciones/index.php', [
      'conversaciones' => $conversationService->listForUser((int) $user['id']),
    ]);
  } catch (Throwable $exception) {
    error_log($exception->getMessage());
    return $renderError($response, 500, 'No se pudieron cargar tus conversaciones.');
  }
};

$controllers['conversations_post_conversaciones'] = function ($request, $response) use ($loginUrl, $conversationService) {
  $data = $request->getParsedBody() ?? [];
  $productId = filter_var($data['producto_id'] ?? null, FILTER_VALIDATE_INT);
  $storeId = filter_var($data['emprendimiento_id'] ?? null, FILTER_VALIDATE_INT);
  $returnPath = $productId !== false && $productId > 0
    ? '/productos/' . $productId
    : ($storeId !== false && $storeId > 0 ? '/emprendimientos/' . $storeId : '/emprendimientos');

  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', $loginUrl($returnPath))->withStatus(303);
  }

  try {
    $result = $conversationService->start(
      (int) $user['id'],
      $data['producto_id'] ?? null,
      $data['emprendimiento_id'] ?? null
    );
    if ($result['outcome'] === 'missing_target') {
      $_SESSION['flash'] = 'No pudimos identificar el producto o emprendimiento de la consulta.';
      return $response->withHeader('Location', $returnPath)->withStatus(303);
    }
    if ($result['outcome'] === 'unavailable') {
      $_SESSION['flash'] = 'Ese emprendimiento o producto no está disponible para consultas.';
      return $response->withHeader('Location', $returnPath)->withStatus(303);
    }
    if ($result['outcome'] === 'self') {
      $_SESSION['flash'] = 'No podés iniciar una conversación con tu propio emprendimiento.';
      return $response->withHeader('Location', $returnPath)->withStatus(303);
    }

    return $response->withHeader('Location', '/conversaciones/' . $result['conversationId'])->withStatus(303);
  } catch (Throwable $exception) {
    error_log($exception->getMessage());
    $_SESSION['flash'] = 'No se pudo iniciar la conversación. Intentá nuevamente.';
    return $response->withHeader('Location', $returnPath)->withStatus(303);
  }
};

$controllers['conversations_get_conversaciones_id'] = function ($_request, $response, array $args) use ($renderer, $loginUrl, $renderError, $conversationService) {
  $response = $response->withHeader('Cache-Control', 'no-store')
    ->withHeader('Referrer-Policy', 'no-referrer');
  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', $loginUrl('/conversaciones'))->withStatus(303);
  }

  try {
    $result = $conversationService->conversation($args['id'] ?? null, (int) $user['id']);
    if ($result === false) {
      return $renderError($response, 404, 'No encontramos esa conversación.');
    }
    $_SESSION['pending_notification_count'] = $result['pendingCount'];
    return view($renderer, $response, '/conversaciones/show.php', [
      'conversacion' => $result['conversation'],
      'mensajes' => $result['messages'],
      'currentUserId' => (int) $user['id'],
      'lastMessageId' => $result['lastMessageId'],
    ]);
  } catch (Throwable $exception) {
    error_log($exception->getMessage());
    return $renderError($response, 500, 'No se pudo cargar la conversación.');
  }
};

$controllers['conversations_post_conversaciones_id_mensajes'] = function ($request, $response, array $args) use ($loginUrl, $renderError, $conversationService) {
  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', $loginUrl('/conversaciones'))->withStatus(303);
  }
  $content = trim((string) (($request->getParsedBody() ?? [])['contenido'] ?? ''));
  try {
    $outcome = $conversationService->send($args['id'] ?? null, (int) $user['id'], $content);
  } catch (Throwable $exception) {
    error_log($exception->getMessage());
    return $renderError($response, 500, 'No se pudo enviar el mensaje.');
  }
  if ($outcome === 'invalid') {
    return $renderError($response, 422, 'El mensaje no es válido.');
  }
  if ($outcome === 'missing') {
    return $renderError($response, 404, 'No encontramos esa conversación.');
  }

  return $response->withHeader('Location', '/conversaciones/' . (int) $args['id'])->withStatus(303);
};

$controllers['conversations_get_conversaciones_id_nuevos'] = function ($request, $response, array $args) use ($renderError, $conversationService) {
  $user = currentUser();
  if ($user === null) {
    return $renderError($response, 404, 'No encontramos esa conversación.');
  }

  try {
    $result = $conversationService->newMessages(
      $args['id'] ?? null,
      (int) $user['id'],
      $request->getQueryParams()['despues'] ?? 0
    );
    if ($result === false) {
      return $renderError($response, 404, 'No encontramos esa conversación.');
    }
    $_SESSION['pending_notification_count'] = $result['pendingCount'];
    $messages = array_map(static fn(array $message): array => [
      'id' => (int) $message['id'],
      'remitente_id' => (int) $message['remitente_id'],
      'contenido' => (string) $message['contenido'],
      'creado_en' => (string) $message['creado_en'],
    ], $result['messages']);
    $response->getBody()->write(json_encode(
      ['mensajes' => $messages],
      JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE
    ));
    return $response->withHeader('Content-Type', 'application/json; charset=UTF-8')
      ->withHeader('Cache-Control', 'no-store');
  } catch (Throwable $exception) {
    error_log($exception->getMessage());
    return $renderError($response, 500, 'No se pudieron actualizar los mensajes.');
  }
};
