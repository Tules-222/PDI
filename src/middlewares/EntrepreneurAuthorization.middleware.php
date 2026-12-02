<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class EntrepreneurAuthorizationMiddleware implements MiddlewareInterface
{
  private Closure $loginUrl;

  public function __construct(
    private ResponseFactoryInterface $responseFactory,
    callable $loginUrl
  ) {
    $this->loginUrl = Closure::fromCallable($loginUrl);
  }

  public function process(
    ServerRequestInterface $request,
    RequestHandlerInterface $handler
  ): ResponseInterface {
    $user = AuthorizationService::currentUser();
    if ($user === null) {
      return $this->responseFactory->createResponse(303)
        ->withHeader('Location', ($this->loginUrl)('/mi-puesto'));
    }

    if ($user['rol'] !== 'emprendedor') {
      return $this->responseFactory->createResponse(303)
        ->withHeader('Location', '/mi-puesto');
    }

    return $handler->handle($request);
  }
}
