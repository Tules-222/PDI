<?php

declare(strict_types=1);

use Slim\Factory\AppFactory;
use Slim\Views\PhpRenderer;
use Dotenv\Dotenv;

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/database/database.php';
require_once __DIR__ . '/utils/html.php';
require_once __DIR__ . '/utils/auth.php';
require_once __DIR__ . '/utils/view.php';
require_once __DIR__ . '/persistence/User.persistence.php';
require_once __DIR__ . '/persistence/Notification.persistence.php';
require_once __DIR__ . '/persistence/Audit.persistence.php';
require_once __DIR__ . '/persistence/Product.persistence.php';
require_once __DIR__ . '/persistence/Vendor.persistence.php';
require_once __DIR__ . '/persistence/OwnedContent.persistence.php';
require_once __DIR__ . '/persistence/Payment.persistence.php';
require_once __DIR__ . '/persistence/Entrepreneur.persistence.php';
require_once __DIR__ . '/persistence/Cart.persistence.php';
require_once __DIR__ . '/persistence/Conversation.persistence.php';
require_once __DIR__ . '/persistence/Order.persistence.php';
require_once __DIR__ . '/persistence/Admin.persistence.php';
require_once __DIR__ . '/persistence/ProductWorkflow.persistence.php';
require_once __DIR__ . '/persistence/Store.persistence.php';
require_once __DIR__ . '/services/AccountState.service.php';
require_once __DIR__ . '/services/Product.service.php';
require_once __DIR__ . '/services/Vendor.service.php';
require_once __DIR__ . '/services/OwnedContent.service.php';
require_once __DIR__ . '/services/Notification.service.php';
require_once __DIR__ . '/services/Payment.service.php';
require_once __DIR__ . '/services/Entrepreneur.service.php';
require_once __DIR__ . '/services/Catalog.service.php';
require_once __DIR__ . '/services/Cart.service.php';
require_once __DIR__ . '/services/Conversation.service.php';
require_once __DIR__ . '/services/Order.service.php';
require_once __DIR__ . '/services/Admin.service.php';
require_once __DIR__ . '/services/ProductWorkflow.service.php';
require_once __DIR__ . '/services/StoreWorkflow.service.php';
require_once __DIR__ . '/services/Store.service.php';
require_once __DIR__ . '/services/Georef.service.php';
require_once __DIR__ . '/services/PasswordResetMailer.service.php';
require_once __DIR__ . '/services/PasswordReset.service.php';
require_once __DIR__ . '/services/User.service.php';
require_once __DIR__ . '/services/Authorization.service.php';
require_once __DIR__ . '/middlewares/AccountState.middleware.php';
require_once __DIR__ . '/middlewares/Csrf.middleware.php';
require_once __DIR__ . '/middlewares/AdminAuthorization.middleware.php';
require_once __DIR__ . '/middlewares/EntrepreneurAuthorization.middleware.php';
require_once __DIR__ . '/middlewares/register.middleware.php';

Dotenv::createImmutable(__DIR__ . '/..')->safeLoad();

$env = $_ENV['APP_ENV'] ?? 'prod';
$allowedEnvs = ['dev', 'prod'];

if (!in_array($env, $allowedEnvs, true)) {
  throw new RuntimeException("APP_ENV inválido: $env");
}

$debug = $env === "dev";

if (session_status() !== PHP_SESSION_ACTIVE) {
  ini_set('session.use_strict_mode', '1');
  session_set_cookie_params([
    'httponly' => true,
    'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'samesite' => 'Lax',
    'path' => '/',
  ]);
  session_start();
}

$app = AppFactory::create();

$database = new Database();
$userRepository = new UserRepository($database);
$auditRepository = new AuditRepository($database);
$vendorRepository = new VendorRepository($database);
$notificationRepository = new NotificationRepository($database);
$notificationService = new NotificationService($notificationRepository);
$accountStateService = new AccountStateService($userRepository, $notificationRepository);
$ownedContentRepository = new OwnedContentRepository($database);
$productRepository = new ProductRepository($database);
$ownedContentService = new OwnedContentService($ownedContentRepository, $productRepository);
$paymentRepository = new PaymentRepository($database);
$paymentService = new PaymentService($paymentRepository);
$entrepreneurRepository = new EntrepreneurRepository($database);
$entrepreneurService = new EntrepreneurService($entrepreneurRepository);
$catalogService = new CatalogService($productRepository);
$cartRepository = new CartRepository($database);
$cartService = new CartService($cartRepository);
$conversationRepository = new ConversationRepository($database);
$conversationService = new ConversationService($conversationRepository, $notificationRepository);
$orderRepository = new OrderRepository($database);
$orderService = new OrderService($orderRepository);
$adminRepository = new AdminRepository($database);
$adminService = new AdminService(
  $adminRepository,
  $productRepository,
  (string) ($_ENV['ADMIN_PIN'] ?? $_ENV['ADMIN_PASS'] ?? '')
);
$productWorkflowRepository = new ProductWorkflowRepository($database);
$productWorkflowService = new ProductWorkflowService($productWorkflowRepository);
$storeRepository = new StoreRepository($database);
$storeWorkflowService = new StoreWorkflowService($storeRepository, $productRepository);
$vendorService = new VendorService($vendorRepository);
$passwordResetMailer = new PasswordResetMailer();
$passwordResetService = new PasswordResetService($userRepository, $passwordResetMailer);
$userService = new UserService($userRepository, $auditRepository, $passwordResetService);

registerRequestMiddlewares($app, $accountStateService);

$renderer = new PhpRenderer(
  templatePath: __DIR__ . '/views',
  attributes: ['title' => 'Emprendi'],
);

$renderError = static function ($response, int $status, string $message) use ($renderer) {
  return view($renderer, $response->withStatus($status), 'error.php', [
    'error' => $message,
  ]);
};

$loginUrl = static fn(string $path): string => '/usuarios/login?return_to=' . rawurlencode($path);
$routeMiddlewares = [
  'csrf' => new CsrfMiddleware($app->getResponseFactory(), $renderError),
  'admin' => new AdminAuthorizationMiddleware($app->getResponseFactory()),
  'entrepreneur' => new EntrepreneurAuthorizationMiddleware($app->getResponseFactory(), $loginUrl),
];

$modules = [
  'georef',
  'entrepreneurs',
  'products',
  'conversations',
  'stores',
  'mis_emprendimientos',
  'pages',
  'vendors',
  'users',
  'mis_productos',
  'cart',
  'orders',
  'notifications',
  'payments',
  'admin',
];
$controllers = [];
$routeDefinitions = [];
foreach ($modules as $module) {
  require __DIR__ . '/controllers/' . $module . '.controller.php';
}
foreach ($modules as $module) {
  require __DIR__ . '/routes/' . $module . '.routes.php';
}
require __DIR__ . '/routes/register.routes.php';

registerErrorMiddleware($app, $debug);

return $app;
