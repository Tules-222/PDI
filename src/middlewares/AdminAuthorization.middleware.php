<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class AdminAuthorizationMiddleware implements MiddlewareInterface
{
  public function __construct(private ResponseFactoryInterface $responseFactory)
  {
  }

  public function process(
    ServerRequestInterface $request,
    RequestHandlerInterface $handler
  ): ResponseInterface {
    if (($_SESSION['admin_authenticated'] ?? false) === true) {
      return $handler->handle($request);
    }

    return $this->responseFactory->createResponse(303)
      ->withHeader('Location', '/admin');
  }
}
