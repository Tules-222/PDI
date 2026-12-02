<?php

$runMutation = static function ($response, callable $operation, string $location, string $failureMessage) {
  try {
    $result = $operation();
    if (($result['message'] ?? '') !== '') {
      $_SESSION['flash'] = $result['message'];
    }
  } catch (Throwable $exception) {
    error_log($exception->getMessage());
    $_SESSION['flash'] = $failureMessage;
  }
  return $response->withHeader('Location', $location)->withStatus(303);
};

$renderAdminPanel = static function ($response, bool $includeData = true, array $viewData = []) use ($renderer, $renderError, $adminService) {
  $data = [
    'productos' => [],
    'usuarios' => [],
    'reportes' => [],
    'reportesUsuarios' => [],
    'categorias' => $adminService->categories(),
  ];
  if ($includeData) {
    try {
      $data = [...$data, ...$adminService->dashboardData()];
    } catch (Throwable $exception) {
      error_log($exception->getMessage());
      return $renderError($response, 500, 'No se pudo cargar el panel de administración.');
    }
  }
  return view($renderer, $response, '/admin/index.php', [
    'adminPanel' => true,
    'adminAuthenticated' => ($_SESSION['admin_authenticated'] ?? false) === true,
    ...$data,
    ...$viewData,
  ]);
};

$controllers['admin_get_admin_conversaciones'] = function ($request, $response) use ($renderer, $renderError, $adminService) {
  try {
    return view($renderer, $response, '/admin/conversaciones.php', [
      'adminPanel' => true,
      'conversaciones' => $adminService->conversations(),
    ]);
  } catch (Throwable $exception) {
    error_log($exception->getMessage());
    return $renderError($response, 500, 'No se pudieron cargar las conversaciones para revisión.');
  }
};

$controllers['admin_post_admin_conversaciones_id_acceso'] = function ($request, $response, array $args) use ($adminService) {
  $data = $request->getParsedBody() ?? [];
  $reason = trim((string) ($data['motivo'] ?? ''));
  try {
    $result = $adminService->requestConversationAccess(
      $args['id'] ?? null,
      $reason,
      hash('sha256', session_id())
    );
    if ($result['code'] === 'granted') {
      $_SESSION['admin_chat_access'][$result['id']] = [
        'expires_at' => time() + 300,
        'motivo' => $reason,
      ];
      return $response->withHeader('Location', '/admin/conversaciones/' . $result['id'])->withStatus(303);
    }
    $_SESSION['flash'] = $result['message'];
  } catch (Throwable $exception) {
    error_log($exception->getMessage());
    $_SESSION['flash'] = 'No se pudo registrar el acceso administrativo.';
  }
  return $response->withHeader('Location', '/admin/conversaciones')->withStatus(303);
};

$controllers['admin_get_admin_conversaciones_id'] = function ($request, $response, array $args) use ($renderer, $renderError, $adminService) {
  $response = $response->withHeader('Cache-Control', 'no-store')
    ->withHeader('Referrer-Policy', 'no-referrer');
  $id = filter_var($args['id'] ?? null, FILTER_VALIDATE_INT);
  $grant = $id !== false ? ($_SESSION['admin_chat_access'][$id] ?? null) : null;
  if (
    $id === false
    || $id < 1
    || !is_array($grant)
    || !isset($grant['expires_at'], $grant['motivo'])
    || (int) $grant['expires_at'] < time()
  ) {
    if ($id !== false) {
      unset($_SESSION['admin_chat_access'][$id]);
    }
    $_SESSION['flash'] = 'Para ver el contenido, registrá un motivo de acceso en la lista de conversaciones.';
    return $response->withHeader('Location', '/admin/conversaciones')->withStatus(303);
  }
  unset($_SESSION['admin_chat_access'][$id]);

  try {
    $conversation = $adminService->conversation((int) $id);
    if ($conversation === false) {
      return $renderError($response, 404, 'No encontramos esa conversación.');
    }
    return view($renderer, $response, '/admin/conversacion.php', [
      'adminPanel' => true,
      ...$conversation,
      'motivoAcceso' => $grant['motivo'],
    ]);
  } catch (Throwable $exception) {
    error_log($exception->getMessage());
    return $renderError($response, 500, 'No se pudo cargar el contenido de la conversación.');
  }
};

$controllers['admin_get_admin_compras'] = function ($request, $response) use ($renderer) {
  return view($renderer, $response, '/admin/compras.php', ['adminPanel' => true]);
};

$controllers['admin_get_admin_ofertas'] = function ($request, $response) use ($renderer, $renderError, $adminService) {
  try {
    return view($renderer, $response, '/admin/ofertas.php', [
      'adminPanel' => true,
      'ofertas' => $adminService->offers(),
    ]);
  } catch (Throwable $exception) {
    error_log($exception->getMessage());
    return $renderError($response, 500, 'No se pudieron cargar las ofertas pendientes.');
  }
};

$controllers['admin_post_admin_ofertas_id_revisar'] = function ($request, $response, array $args) use ($runMutation, $adminService) {
  $data = $request->getParsedBody() ?? [];
  return $runMutation(
    $response,
    static fn() => $adminService->reviewOffer(
      $args['id'] ?? null,
      (string) ($data['accion'] ?? ''),
      trim((string) ($data['motivo'] ?? ''))
    ),
    '/admin/ofertas',
    'No se pudo registrar la decisión sobre la oferta.'
  );
};

$controllers['admin_get_admin_auditoria'] = function ($request, $response) use ($renderer, $renderError, $adminService) {
  $query = $request->getQueryParams();
  $filters = [
    'desde' => trim((string) ($query['desde'] ?? '')),
    'hasta' => trim((string) ($query['hasta'] ?? '')),
    'actor' => trim((string) ($query['actor'] ?? '')),
    'entidad' => trim((string) ($query['entidad'] ?? '')),
    'accion' => trim((string) ($query['accion'] ?? '')),
  ];
  if (!$adminService->validAuditFilters($filters)) {
    return view($renderer, $response->withStatus(422), '/admin/auditoria.php', [
      'adminPanel' => true,
      'filters' => $filters,
      'error' => 'Revisá los filtros: las fechas deben ser válidas y el rango no puede invertirse.',
      'entries' => [],
    ]);
  }
  try {
    return view($renderer, $response, '/admin/auditoria.php', [
      'adminPanel' => true,
      'filters' => $filters,
      'entries' => $adminService->auditEntries($filters),
    ]);
  } catch (Throwable $exception) {
    error_log($exception->getMessage());
    return $renderError($response, 500, 'No se pudo consultar la auditoría.');
  }
};

$controllers['admin_post_admin_compras_consultar'] = function ($request, $response) use ($renderer, $adminService) {
  $data = $request->getParsedBody() ?? [];
  $purchaseId = $data['compra_id'] ?? '';
  $reason = trim((string) ($data['motivo'] ?? ''));
  try {
    $result = $adminService->purchase($purchaseId, $reason);
    if ($result['code'] === 'invalid') {
      return view($renderer, $response->withStatus(422), '/admin/compras.php', [
        'adminPanel' => true,
        'compraId' => $purchaseId,
        'motivo' => $reason,
        'error' => $result['message'],
      ]);
    }
    if ($result['code'] === 'missing') {
      return view($renderer, $response->withStatus(404), '/admin/compras.php', [
        'adminPanel' => true,
        'compraId' => $result['compraId'],
        'motivo' => $result['motivo'],
        'error' => $result['message'],
      ]);
    }
    return view($renderer, $response, '/admin/compras.php', [
      'adminPanel' => true,
      ...$result,
    ]);
  } catch (Throwable $exception) {
    error_log($exception->getMessage());
    return view($renderer, $response->withStatus(500), '/admin/compras.php', [
      'adminPanel' => true,
      'compraId' => $purchaseId,
      'motivo' => $reason,
      'error' => 'No se pudo consultar el historial de la compra.',
    ]);
  }
};

$controllers['admin_get_admin'] = function ($request, $response) use ($renderAdminPanel) {
  return $renderAdminPanel($response, ($_SESSION['admin_authenticated'] ?? false) === true);
};

$controllers['admin_post_admin'] = function ($request, $response) use ($renderAdminPanel, $adminService) {
  $data = $request->getParsedBody() ?? [];
  $providedPin = (string) ($data['pin'] ?? '');
  if (!$adminService->verifyPin($providedPin)) {
    return $renderAdminPanel($response->withStatus(401), false, [
      'error' => 'El PIN ingresado no es correcto.',
    ]);
  }
  session_regenerate_id(true);
  $_SESSION['admin_authenticated'] = true;
  return $response->withHeader('Location', '/admin')->withStatus(303);
};

$controllers['admin_post_admin_logout'] = function ($request, $response) {
  unset($_SESSION['admin_authenticated']);
  unset($_SESSION['admin_chat_access']);
  return $response->withHeader('Location', '/admin')->withStatus(303);
};

$controllers['admin_get_admin_login'] = static fn($request, $response) => $response->withHeader('Location', '/admin')->withStatus(303);
$controllers['admin_get_admin_productos'] = static fn($request, $response) => $response->withHeader('Location', '/admin')->withStatus(303);
$controllers['admin_get_admin_usuarios'] = static fn($request, $response) => $response->withHeader('Location', '/admin#usuarios')->withStatus(303);

$moderateProduct = static function ($request, $response, array $args, string $state, ?string $reason = null) use ($runMutation, $adminService) {
  return $runMutation(
    $response,
    static fn() => $adminService->moderateProduct($args['id'] ?? null, $state, $reason),
    '/admin#productos',
    'No se pudo actualizar la publicación.'
  );
};

$controllers['admin_post_admin_productos_id_aprobar'] = static function ($request, $response, array $args) use ($moderateProduct) {
  return $moderateProduct($request, $response, $args, 'aprobado');
};

$controllers['admin_post_admin_reportes_id_accion'] = function ($request, $response, array $args) use ($runMutation, $adminService) {
  $data = $request->getParsedBody() ?? [];
  return $runMutation(
    $response,
    static fn() => $adminService->resolveProductReport(
      $args['id'] ?? null,
      (string) ($data['accion'] ?? ''),
      trim((string) ($data['motivo'] ?? ''))
    ),
    '/admin#reportes',
    'No se pudo procesar el reporte.'
  );
};

$controllers['admin_post_admin_reportes_usuarios_id_accion'] = function ($request, $response, array $args) use ($runMutation, $adminService) {
  $data = $request->getParsedBody() ?? [];
  return $runMutation(
    $response,
    static fn() => $adminService->resolveUserReport(
      $args['id'] ?? null,
      (string) ($data['accion'] ?? ''),
      trim((string) ($data['motivo'] ?? ''))
    ),
    '/admin#reportes-cuentas',
    'No se pudo procesar el reporte de cuenta.'
  );
};

$controllers['admin_post_admin_productos_id_rechazar'] = static function ($request, $response, array $args) use ($moderateProduct) {
  $data = $request->getParsedBody() ?? [];
  return $moderateProduct($request, $response, $args, 'rechazado', trim((string) ($data['motivo'] ?? '')));
};

$controllers['admin_post_admin_usuarios_id_editar'] = function ($request, $response, array $args) use ($runMutation, $adminService) {
  $data = $request->getParsedBody() ?? [];
  $user = [
    'nombre' => trim((string) ($data['nombre'] ?? '')),
    'gmail' => strtolower(trim((string) ($data['gmail'] ?? ''))),
    'telefono' => trim((string) ($data['telefono'] ?? '')),
    'direccion' => trim((string) ($data['direccion'] ?? '')),
  ];
  return $runMutation(
    $response,
    static fn() => $adminService->updateUser($args['id'] ?? null, $user),
    '/admin#usuarios',
    'No se pudieron actualizar los datos del usuario.'
  );
};

$controllers['admin_post_admin_usuarios_id_estado'] = function ($request, $response, array $args) use ($runMutation, $adminService) {
  $data = $request->getParsedBody() ?? [];
  return $runMutation(
    $response,
    static fn() => $adminService->changeUserState(
      $args['id'] ?? null,
      (string) ($data['estado'] ?? ''),
      trim((string) ($data['motivo'] ?? ''))
    ),
    '/admin#usuarios',
    'No se pudo cambiar el estado de la cuenta.'
  );
};

$controllers['admin_post_admin_usuarios_id_eliminar'] = function ($request, $response, array $args) use ($runMutation, $adminService) {
  $data = $request->getParsedBody() ?? [];
  return $runMutation(
    $response,
    static fn() => $adminService->deleteUser(
      $args['id'] ?? null,
      trim((string) ($data['motivo'] ?? ''))
    ),
    '/admin#usuarios',
    'No se pudo eliminar la cuenta.'
  );
};
