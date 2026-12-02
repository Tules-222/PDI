<?php

$controllers['payments_post_integraciones_mercadopago_webhook'] = function ($request, $response) use ($renderError, $paymentService) {
  $query = $request->getQueryParams();
  $dataId = (string) ($query['data.id'] ?? ($query['data']['id'] ?? ''));
  try {
    $result = $paymentService->processWebhook(
      $dataId,
      $request->getHeaderLine('x-signature'),
      $request->getHeaderLine('x-request-id')
    );
    if ($result['outcome'] === 'unauthorized') {
      return $response->withStatus(401);
    }
    if ($result['outcome'] === 'invalid') {
      return $response->withStatus(400);
    }
    if ($result['outcome'] === 'processed') {
      return $response->withStatus(200);
    }
    error_log('Resultado inesperado al procesar el webhook de pago.');
    return $renderError($response, 500, 'No se pudo procesar la notificación de pago.');
  } catch (Throwable $exception) {
    error_log($exception->getMessage());
    return $renderError($response, 500, 'No se pudo procesar la notificación de pago.');
  }
};

