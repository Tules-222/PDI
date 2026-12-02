<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class CsrfMiddleware implements MiddlewareInterface
{
  private Closure $renderError;

  public function __construct(
    private ResponseFactoryInterface $responseFactory,
    callable $renderError
  ) {
    $this->renderError = Closure::fromCallable($renderError);
  }

  public function process(
    ServerRequestInterface $request,
    RequestHandlerInterface $handler
  ): ResponseInterface {
    if (AuthorizationService::csrfIsValid($request->getParsedBody())) {
      return $handler->handle($request);
    }

    return ($this->renderError)(
      $this->responseFactory->createResponse(),
      403,
      'La sesión del formulario venció. Volvé a intentarlo.'
    );
  }
}
