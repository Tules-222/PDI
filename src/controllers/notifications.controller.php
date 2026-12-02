<?php

$controllers['notifications_get_notificaciones'] = function ($request, $response) use ($renderer, $loginUrl, $renderError, $notificationService) {
  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', $loginUrl('/notificaciones'))->withStatus(303);
  }
  $result = $notificationService->listForUser((int) $user['id']);
  if ($result['outcome'] === 'error') {
    return $renderError($response, 500, 'No se pudieron cargar tus notificaciones.');
  }

  return view($renderer, $response, '/notificaciones/index.php', [
    'notificaciones' => $result['notifications'],
    'mensajesSinLeer' => $result['unreadMessages'],
  ]);
};

$controllers['notifications_post_notificaciones_leer'] = function ($request, $response) use ($notificationService) {
  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', '/usuarios/login')->withStatus(303);
  }
  $result = $notificationService->markRead((int) $user['id']);
  $_SESSION['pending_notification_count'] = $result['pendingCount'];
  return $response->withHeader('Location', '/notificaciones')->withStatus(303);
};

