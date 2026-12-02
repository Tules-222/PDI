<?php

$showRegistration = static fn($_request, $response) => view($renderer, $response, '/usuario/register.php');

$controllers['users_post_usuarios_id_reportar'] = function ($request, $response, array $args) use ($renderError, $loginUrl, $userService) {
  $data = $request->getParsedBody() ?? [];
  $result = $userService->reportUser(
    $args['id'] ?? null,
    $data['motivo'] ?? '',
    $data['detalle'] ?? '',
    currentUser()
  );
  if ($result['outcome'] === 'invalid') {
    $_SESSION['flash'] = 'Elegí un motivo válido y explicalo en al menos 10 caracteres.';
    return $response->withHeader('Location', '/emprendimientos')->withStatus(303);
  }
  if ($result['outcome'] === 'unauthenticated') {
    return $response->withHeader('Location', $loginUrl('/emprendimientos'))->withStatus(303);
  }
  if ($result['outcome'] === 'self') {
    $_SESSION['flash'] = 'No podés reportar tu propia cuenta.';
    return $response->withHeader('Location', '/emprendimientos')->withStatus(303);
  }
  if ($result['outcome'] === 'not_found') {
    return $renderError($response, 404, 'No encontramos esa cuenta.');
  }
  if ($result['outcome'] === 'duplicate') {
    $_SESSION['flash'] = 'Ya enviaste un reporte de esta cuenta; el equipo lo revisará.';
  } elseif ($result['outcome'] === 'sent') {
    $_SESSION['flash'] = 'Gracias por avisarnos. El equipo revisará esta cuenta.';
  } else {
    return $renderError($response, 500, 'No se pudo enviar el reporte de cuenta.');
  }

  return $response->withHeader('Location', '/emprendimientos')->withStatus(303);
};

$controllers['users_get_usuarios_register'] = $showRegistration;
$controllers['users_get_usuarios_create'] = $showRegistration;

$controllers['users_get_usuarios_login'] = function ($request, $response) use ($renderer) {
  return view($renderer, $response, '/usuario/login.php', [
    'returnTo' => safeReturnPath($request->getQueryParams()['return_to'] ?? '/'),
  ]);
};

$controllers['users_get_usuarios_recuperar'] = function ($_request, $response) use ($renderer, $userService) {
  return view($renderer, $response, '/usuario/recover.php', [
    'smtpConfigured' => $userService->smtpConfigured(),
  ]);
};

$controllers['users_post_usuarios_recuperar'] = function ($request, $response) use ($renderer, $userService) {
  $data = $request->getParsedBody() ?? [];
  $result = $userService->requestRecovery((string) ($data['gmail'] ?? ''));
  if ($result['outcome'] === 'smtp_unconfigured') {
    return view($renderer, $response->withStatus(503), '/usuario/recover.php', [
      'smtpConfigured' => false,
      'error' => 'La recuperación por correo no está configurada. Contactá al soporte del sitio.',
    ]);
  }
  if ($result['outcome'] === 'invalid_email') {
    return view($renderer, $response->withStatus(422), '/usuario/recover.php', [
      'smtpConfigured' => true,
      'email' => $result['email'],
      'error' => 'Ingresá una dirección de correo válida.',
    ]);
  }
  if ($result['outcome'] === 'mail_failed') {
    return view($renderer, $response->withStatus(503), '/usuario/recover.php', [
      'smtpConfigured' => true,
      'error' => 'No se pudo enviar el correo de recuperación. Intentá nuevamente más tarde.',
    ]);
  }
  if ($result['outcome'] === 'error') {
    return view($renderer, $response->withStatus(500), '/usuario/recover.php', [
      'smtpConfigured' => true,
      'error' => 'No se pudo procesar la recuperación. Intentá nuevamente más tarde.',
    ]);
  }

  if ($result['outcome'] === 'sent') {
    return view($renderer, $response, '/usuario/recover.php', [
      'smtpConfigured' => true,
      'sent' => true,
    ]);
  }
  return view($renderer, $response->withStatus(500), '/usuario/recover.php', [
    'smtpConfigured' => true,
    'error' => 'No se pudo procesar la recuperación. Intentá nuevamente más tarde.',
  ]);
};

$controllers['users_get_usuarios_restablecer'] = function ($request, $response) use ($renderer, $renderError, $userService) {
  $response = $response
    ->withHeader('Cache-Control', 'no-store')
    ->withHeader('Referrer-Policy', 'no-referrer')
    ->withHeader('X-Robots-Tag', 'noindex');
  $token = (string) ($request->getQueryParams()['token'] ?? '');
  $result = $userService->validateResetToken($token);
  if ($result === 'error') {
    return $renderError($response, 500, 'No se pudo validar el enlace de recuperación.');
  }
  if ($result !== 'valid') {
    return $renderError($response, 400, 'El enlace de recuperación no es válido o venció.');
  }

  return view($renderer, $response, '/usuario/reset-password.php', [
    'token' => $token,
  ]);
};

$controllers['users_post_usuarios_restablecer'] = function ($request, $response) use ($renderer, $userService) {
  $response = $response
    ->withHeader('Cache-Control', 'no-store')
    ->withHeader('Referrer-Policy', 'no-referrer')
    ->withHeader('X-Robots-Tag', 'noindex');
  $data = $request->getParsedBody() ?? [];
  $token = (string) ($data['token'] ?? '');
  $result = $userService->resetPassword(
    $token,
    (string) ($data['password'] ?? ''),
    (string) ($data['password_confirmation'] ?? '')
  );
  switch ($result['outcome']) {
    case 'invalid_token':
      return view($renderer, $response->withStatus(400), '/usuario/reset-password.php', [
        'error' => 'El enlace de recuperación no es válido o venció.',
      ]);
    case 'invalid_password':
      return view($renderer, $response->withStatus(422), '/usuario/reset-password.php', [
        'token' => $token,
        'error' => 'La contraseña debe tener entre 8 y 72 bytes.',
      ]);
    case 'password_mismatch':
      return view($renderer, $response->withStatus(422), '/usuario/reset-password.php', [
        'token' => $token,
        'error' => 'Las contraseñas no coinciden.',
      ]);
    case 'error':
      return view($renderer, $response->withStatus(500), '/usuario/reset-password.php', [
        'token' => $token,
        'error' => 'No se pudo actualizar la contraseña. Intentá nuevamente más tarde.',
      ]);
    case 'updated':
      $_SESSION['flash'] = 'Tu contraseña se actualizó. Ya podés iniciar sesión.';
      return $response->withHeader('Location', '/usuarios/login')->withStatus(303);
    default:
      return view($renderer, $response->withStatus(500), '/usuario/reset-password.php', [
        'token' => $token,
        'error' => 'No se pudo actualizar la contraseña. Intentá nuevamente más tarde.',
      ]);
  }
};

$controllers['users_post_usuarios'] = function ($request, $response) use ($renderer, $userService) {
  $data = $request->getParsedBody() ?? [];
  $result = $userService->register(
    $data,
    (string) ($data['password'] ?? ''),
    (string) ($data['password_confirmation'] ?? '')
  );
  $messages = [
    'invalid_role' => 'Elegí si querés participar como visitante o como emprendedor.',
    'invalid_details' => 'Completá los campos y verificá que el teléfono tenga 10 dígitos argentinos.',
    'invalid_address' => 'La dirección, localidad y provincia no coinciden con una dirección existente en Argentina.',
    'georef_unavailable' => 'No pudimos verificar la dirección ahora. Intentá nuevamente cuando el servicio geográfico esté disponible.',
    'invalid_password' => 'La contraseña debe tener entre 8 y 72 bytes.',
    'password_mismatch' => 'Las contraseñas no coinciden.',
    'duplicate_email' => 'Ese correo ya está registrado. Iniciá sesión o usá otro correo.',
    'error' => 'No se pudo crear la cuenta. Intentá nuevamente más tarde.',
  ];
  if ($result['outcome'] === 'created') {
    setAuthenticatedUser($result['authenticatedUser']);
    $_SESSION['flash'] = $result['role'] === 'emprendedor'
      ? 'Tu cuenta de emprendedor ya está lista. Empezá a armar tu puesto.'
      : 'Tu cuenta ya está lista. Recorré la feria y encontrá lo que buscás.';
    return $response->withHeader('Location', $result['role'] === 'emprendedor' ? '/mi-puesto' : '/')->withStatus(303);
  }

  if (!isset($messages[$result['outcome']])) {
    return view($renderer, $response->withStatus(500), '/usuario/register.php', [
      'error' => $messages['error'],
      'formData' => $result['formData'] ?? [],
    ]);
  }
  $status = match ($result['outcome']) {
    'georef_unavailable' => 503,
    'duplicate_email' => 409,
    'error' => 500,
    default => 422,
  };
  return view($renderer, $response->withStatus($status), '/usuario/register.php', [
    'error' => $messages[$result['outcome']],
    'formData' => $result['formData'],
  ]);
};

$controllers['users_post_usuarios_login'] = function ($request, $response) use ($renderer, $userService) {
  $data = $request->getParsedBody() ?? [];
  $returnTo = safeReturnPath($data['return_to'] ?? '/');
  $result = $userService->login(
    (string) ($data['gmail'] ?? ''),
    (string) ($data['password'] ?? '')
  );
  if ($result['outcome'] === 'authenticated') {
    setAuthenticatedUser($result['authenticatedUser']);
    return $response->withHeader('Location', $returnTo)->withStatus(303);
  }
  if ($result['outcome'] === 'error') {
    return view($renderer, $response->withStatus(500), '/usuario/login.php', [
      'error' => 'No se pudo iniciar sesión. Intentá nuevamente más tarde.',
      'returnTo' => $returnTo,
    ]);
  }

  if ($result['outcome'] === 'invalid_credentials') {
    return view($renderer, $response->withStatus(401), '/usuario/login.php', [
      'error' => 'El correo o la contraseña son incorrectos.',
      'returnTo' => $returnTo,
    ]);
  }
  return view($renderer, $response->withStatus(500), '/usuario/login.php', [
    'error' => 'No se pudo iniciar sesión. Intentá nuevamente más tarde.',
    'returnTo' => $returnTo,
  ]);
};

$controllers['users_post_usuarios_logout'] = function ($request, $response) {
  $_SESSION = [];
  session_destroy();
  return $response->withHeader('Location', '/')->withStatus(303);
};

$controllers['users_get_perfil'] = function ($_request, $response) use ($renderer, $renderError, $loginUrl, $userService) {
  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', $loginUrl('/perfil'))->withStatus(303);
  }

  $result = $userService->getProfile((int) $user['id']);
  if ($result['outcome'] === 'not_found') {
    return $renderError($response, 404, 'No encontramos tu cuenta.');
  }
  if ($result['outcome'] === 'error') {
    return $renderError($response, 500, 'No se pudo cargar tu perfil.');
  }

  return view($renderer, $response, '/usuario/profile.php', [
    'profile' => $result['profile'],
  ]);
};

$controllers['users_post_perfil'] = function ($request, $response) use ($renderer, $userService) {
  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', '/usuarios/login')->withStatus(303);
  }

  $data = $request->getParsedBody() ?? [];
  $result = $userService->updateProfile((int) $user['id'], $data);
  if ($result['outcome'] === 'updated') {
    setAuthenticatedUser(['id' => $user['id'], ...$result['profile']]);
    $_SESSION['flash'] = 'Tu perfil se actualizó correctamente.';
    return $response->withHeader('Location', '/perfil')->withStatus(303);
  }
  if ($result['outcome'] === 'duplicate_email') {
    return view($renderer, $response->withStatus(409), '/usuario/profile.php', [
      'profile' => $result['profile'],
      'error' => 'Ese correo ya está registrado en otra cuenta.',
    ]);
  }
  return view($renderer, $response->withStatus($result['outcome'] === 'invalid' ? 422 : 500), '/usuario/profile.php', [
    'profile' => $result['profile'],
    'error' => $result['outcome'] === 'invalid'
      ? 'Revisá los datos. Si cambiás la contraseña, debe tener entre 8 y 72 bytes.'
      : 'No se pudo actualizar el perfil. Intentá nuevamente más tarde.',
  ]);
};
