<?php

$controllers['entrepreneurs_get_mi_puesto'] = function ($_request, $response) use ($renderer, $loginUrl, $renderError, $entrepreneurService) {
  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', $loginUrl('/mi-puesto'))->withStatus(303);
  }

  try {
    $summary = $entrepreneurService->summary((int) $user['id'], $user['rol'] === 'emprendedor');
  } catch (Throwable $exception) {
    error_log($exception->getMessage());
    return $renderError($response, 500, 'No se pudo cargar tu puesto.');
  }

  return view($renderer, $response, '/emprendimientos/puesto.php', [
    'summary' => $summary,
  ]);
};

$controllers['entrepreneurs_post_emprendedor_activar'] = function ($request, $response) use ($loginUrl, $entrepreneurService) {
  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', $loginUrl('/mi-puesto'))->withStatus(303);
  }
  if ($user['rol'] === 'emprendedor') {
    return $response->withHeader('Location', '/mi-puesto')->withStatus(303);
  }

  try {
    $outcome = $entrepreneurService->activate((int) $user['id']);
    if ($outcome === 'inactive') {
      return $response->withHeader('Location', '/usuarios/login')->withStatus(303);
    }
    $_SESSION['usuario']['rol'] = 'emprendedor';
    $_SESSION['flash'] = 'Tu puesto está listo. Ya podés armar tu catálogo y publicar productos.';
    return $response->withHeader('Location', '/mi-puesto')->withStatus(303);
  } catch (Exception $exception) {
    error_log($exception->getMessage());
    $_SESSION['flash'] = 'No se pudo activar tu puesto. Intentá nuevamente.';
    return $response->withHeader('Location', '/mi-puesto')->withStatus(303);
  }
};

$controllers['entrepreneurs_get_mi_rendimiento'] = function ($request, $response) use ($renderer, $loginUrl, $renderError, $entrepreneurService) {
  $user = currentUser();
  if ($user === null) {
    return $response->withHeader('Location', $loginUrl('/mi-rendimiento'))->withStatus(303);
  }

  try {
    return view($renderer, $response, '/vendedores/rendimiento.php', $entrepreneurService->performance((int) $user['id']));
  } catch (Throwable $exception) {
    error_log($exception->getMessage());
    return $renderError($response, 500, 'No se pudo cargar el panel de rendimiento.');
  }
};

