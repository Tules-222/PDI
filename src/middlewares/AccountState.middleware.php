<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class AccountStateMiddleware implements MiddlewareInterface
{
  public function __construct(
    private ResponseFactoryInterface $responseFactory,
    private AccountStateService $accountState
  ) {
  }

  public function process(
    ServerRequestInterface $request,
    RequestHandlerInterface $handler
  ): ResponseInterface {
    $user = $_SESSION['usuario'] ?? null;
    if (is_array($user) && isset($user['id'])) {
      try {
        $state = $this->accountState->forSession((int) $user['id']);
        if ($state['outcome'] === 'inactive') {
          unset($_SESSION['usuario']);
          unset($_SESSION['pending_notification_count']);
          session_regenerate_id(true);
        } else {
          $account = $state['account'];
          $_SESSION['usuario']['nombre'] = (string) $account['nombre'];
          $_SESSION['usuario']['gmail'] = (string) $account['gmail'];
          $_SESSION['usuario']['rol'] = (string) $account['rol'];
          $_SESSION['pending_notification_count'] = $state['pendingNotificationCount'];
        }
      } catch (Throwable $exception) {
        error_log($exception->getMessage());
        $response = $this->responseFactory->createResponse(503)
          ->withHeader('Content-Type', 'text/plain; charset=UTF-8');
        $response->getBody()->write('No se pudo verificar el estado de la cuenta.');
        return $response;
      }
    } else {
      unset($_SESSION['pending_notification_count']);
    }

    return $handler->handle($request);
  }
}
