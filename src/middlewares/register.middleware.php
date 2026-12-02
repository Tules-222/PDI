<?php

declare(strict_types=1);

use Slim\App;

function registerRequestMiddlewares(App $app, AccountStateService $accountState): void
{
  $app->addBodyParsingMiddleware();
  $app->add(new AccountStateMiddleware($app->getResponseFactory(), $accountState));
}

function registerErrorMiddleware(App $app, bool $debug): void
{
  $app->addErrorMiddleware($debug, true, true);
}
