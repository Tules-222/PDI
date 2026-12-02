<?php

declare(strict_types=1);

final class PaymentRepository
{
  public function __construct(private Database $database)
  {
  }

  /**
   * @param array<string, mixed> $payment
   * @return 'invalid'|'duplicate'|'processed'
   */
  public function recordWebhook(int $orderId, string $dataId, array $payment): string
  {
    $pdo = $this->database->getConnection();
    $pdo->beginTransaction();

    try {
      $queryOrder = $pdo->prepare(
        'SELECT id, total, estado, estado_pago, mp_preference_id FROM compras WHERE id = :id FOR UPDATE'
      );
      $queryOrder->execute(['id' => $orderId]);
      $order = $queryOrder->fetch();
      if (
        $order === false
        || !in_array((string) $order['estado'], ['pendiente_pago', 'pagado', 'preparando', 'enviado', 'entregado'], true)
        || (string) ($payment['preference_id'] ?? '') !== (string) $order['mp_preference_id']
        || !is_numeric($payment['transaction_amount'] ?? null)
        || (int) round((float) $payment['transaction_amount'] * 100) !== (int) round((float) $order['total'] * 100)
      ) {
        $pdo->rollBack();
        return 'invalid';
      }

      $eventId = $dataId . ':' . (string) $payment['status'];
      $eventExists = $pdo->prepare('SELECT 1 FROM mercado_pago_eventos WHERE evento_id = :evento_id');
      $eventExists->execute(['evento_id' => $eventId]);
      if ($eventExists->fetchColumn() !== false) {
        $pdo->commit();
        return 'duplicate';
      }

      $pdo->prepare('INSERT INTO mercado_pago_eventos (evento_id, tipo) VALUES (:evento_id, :tipo)')
        ->execute(['evento_id' => $eventId, 'tipo' => 'payment.' . (string) $payment['status']]);
      if ($payment['status'] === 'approved' && $order['estado_pago'] !== 'aprobado') {
        $pdo->prepare(
          "UPDATE compras SET estado_pago = 'aprobado', estado = 'pagado', mp_payment_id = :payment_id WHERE id = :id"
        )->execute(['payment_id' => $dataId, 'id' => $orderId]);
        $pdo->prepare(
          "INSERT INTO notificaciones (usuario_id, tipo, mensaje, enlace) SELECT usuario_id, 'pago', :mensaje, '/mis-compras' FROM compras WHERE id = :id"
        )->execute(['mensaje' => 'El pago del pedido #' . $orderId . ' fue aprobado.', 'id' => $orderId]);
      } elseif (in_array($payment['status'], ['rejected', 'cancelled'], true)) {
        $pdo->prepare('UPDATE compras SET estado_pago = :estado_pago WHERE id = :id AND estado_pago <> \'aprobado\'')
          ->execute(['estado_pago' => (string) $payment['status'], 'id' => $orderId]);
      }

      $pdo->commit();
      return 'processed';
    } catch (Throwable $exception) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      throw $exception;
    }
  }
}
