<?php

$controllers['pages_get_nosotros'] = static function ($_request, $response) use ($renderer) {
  return view($renderer, $response, '/informacion/nosotros.php', [
    'pageTitle' => 'Nosotros | Emprendi',
  ]);
};

$controllers['pages_get_ayuda'] = static function ($_request, $response) use ($renderer) {
  $supportEmail = trim((string) ($_ENV['SUPPORT_EMAIL'] ?? ''));
  if (filter_var($supportEmail, FILTER_VALIDATE_EMAIL) === false) {
    $supportEmail = null;
  }

  return view($renderer, $response, '/informacion/ayuda.php', [
    'pageTitle' => 'Ayuda y soporte | Emprendi',
    'supportEmail' => $supportEmail,
  ]);
};

$controllers['pages_get_home'] = function ($request, $response) use ($renderer, $catalogService) {
  $queryParams = $request->getQueryParams();
  $user = currentUser();
  $data = $catalogService->homeData(
    $queryParams,
    $user === null ? null : (int) $user['id']
  );

  return view($renderer, $response, 'index.php', $data);
};

