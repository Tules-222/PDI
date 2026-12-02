<?php

declare(strict_types=1);

final class OrderRepository
{
  public function __construct(private Database $database)
  {
  }

  public function checkoutData(int $userId): array
  {
    $pdo = $this->database->getConnection();
    $profileStmt = $pdo->prepare(
      'SELECT nombre, telefono, direccion, localidad, provincia, codigo_postal FROM usuarios WHERE id = :id'
    );
    $profileStmt->execute(['id' => $userId]);
    $itemsStmt = $pdo->prepare(
      'SELECT c.cantidad, p.nombre, ' . currentProductPriceSql('p') . ' AS precio, p.precio AS precio_original, ' . productOfferActiveSql('p') . ' AS oferta_vigente, p.oferta_fin, p.stock, p.cantidad_minima, p.estado, p.usuario_id AS vendedor_id, u.estado AS vendedor_estado FROM carrito_items c INNER JOIN productos p ON p.id = c.producto_id INNER JOIN usuarios u ON u.id = p.usuario_id WHERE c.usuario_id = :usuario_id'
    );
    $itemsStmt->execute(['usuario_id' => $userId]);

    return ['profile' => $profileStmt->fetch(), 'items' => $itemsStmt->fetchAll()];
  }

  /**
   * @param callable(array): array $validateCart
   */
  public function createOrdersFromCart(int $userId, array $destination, callable $validateCart): array
  {
    $pdo = $this->database->getConnection();
    $pdo->beginTransaction();

    try {
      $stmt = $pdo->prepare(
        "SELECT c.producto_id, c.cantidad, p.nombre, " . currentProductPriceSql('p') . " AS precio, p.precio AS precio_original, " . productOfferActiveSql('p') . " AS oferta_vigente, p.oferta_fin, p.usuario_id, p.emprendimiento_id, p.estado, p.stock, p.cantidad_minima, p.unidad, e.nombre AS emprendimiento_nombre, e.estado AS emprendimiento_estado, u.estado AS vendedor_estado, COALESCE(u.nombre, 'Vendedor no disponible') AS vendedor_nombre FROM carrito_items c INNER JOIN productos p ON p.id = c.producto_id INNER JOIN emprendimientos e ON e.id = p.emprendimiento_id INNER JOIN usuarios u ON u.id = p.usuario_id WHERE c.usuario_id = :usuario_id ORDER BY p.id FOR UPDATE"
      );
      $stmt->execute(['usuario_id' => $userId]);
      $validated = $validateCart($stmt->fetchAll());
      if (($validated['outcome'] ?? null) !== 'ready') {
        $pdo->rollBack();
        return $validated;
      }

      $order = $pdo->prepare(
        "INSERT INTO compras (usuario_id, estado, total, moneda, estado_pago, envio_proveedor, envio_estado, destino_nombre, destino_direccion, destino_localidad, destino_provincia, destino_codigo_postal, destino_telefono) VALUES (:usuario_id, 'pendiente_envio', :total, 'ARS', 'sin_pago', 'correo_argentino', 'cotizacion_pendiente', :destino_nombre, :destino_direccion, :destino_localidad, :destino_provincia, :destino_codigo_postal, :destino_telefono)"
      );
      $insertItem = $pdo->prepare(
        'INSERT INTO compra_items (compra_id, producto_id, vendedor_id, emprendimiento_id, nombre_emprendimiento, nombre_producto, nombre_vendedor, precio_unitario, cantidad, producto_unidad) VALUES (:compra_id, :producto_id, :vendedor_id, :emprendimiento_id, :nombre_emprendimiento, :nombre_producto, :nombre_vendedor, :precio_unitario, :cantidad, :producto_unidad)'
      );
      $reserveStock = $pdo->prepare(
        "UPDATE productos SET stock = stock - :cantidad WHERE id = :id AND estado = 'aprobado' AND stock >= :minimum_stock AND EXISTS (SELECT 1 FROM emprendimientos e WHERE e.id = productos.emprendimiento_id AND e.estado = 'activo')"
      );
      $notifySeller = $pdo->prepare(
        "INSERT INTO notificaciones (usuario_id, tipo, mensaje, enlace) VALUES (:usuario_id, 'pedido', :mensaje, '/ventas')"
      );

      foreach ($validated['orders'] as $sellerId => $sellerOrder) {
        $order->execute([
          'usuario_id' => $userId,
          'total' => $sellerOrder['total'],
          'destino_nombre' => $destination['nombre'],
          'destino_direccion' => $destination['direccion'],
          'destino_localidad' => $destination['localidad'],
          'destino_provincia' => $destination['provincia'],
          'destino_codigo_postal' => $destination['codigo_postal'],
          'destino_telefono' => $destination['telefono'],
        ]);
        $orderId = (int) $pdo->lastInsertId();

        foreach ($sellerOrder['items'] as $item) {
          $reserveStock->execute([
            'cantidad' => (int) $item['cantidad'],
            'minimum_stock' => (int) $item['cantidad'],
            'id' => (int) $item['producto_id'],
          ]);
          if ($reserveStock->rowCount() !== 1) {
            throw new RuntimeException('El stock cambió mientras se confirmaba el pedido.');
          }
          $insertItem->execute([
            'compra_id' => $orderId,
            'producto_id' => $item['producto_id'],
            'vendedor_id' => $sellerId,
            'emprendimiento_id' => $item['emprendimiento_id'],
            'nombre_emprendimiento' => $item['emprendimiento_nombre'],
            'nombre_producto' => $item['nombre'],
            'nombre_vendedor' => $item['vendedor_nombre'],
            'precio_unitario' => $item['precio'],
            'cantidad' => $item['cantidad'],
            'producto_unidad' => $item['unidad'],
          ]);
        }
        $notifySeller->execute([
          'usuario_id' => $sellerId,
          'mensaje' => 'Recibiste el pedido #' . $orderId . '. Cotizá el envío desde Ventas.',
        ]);
      }

      $clearCart = $pdo->prepare('DELETE FROM carrito_items WHERE usuario_id = :usuario_id');
      $clearCart->execute(['usuario_id' => $userId]);
      $pdo->commit();

      return ['outcome' => 'created'];
    } catch (Throwable $exception) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      throw $exception;
    }
  }

  public function purchasesForBuyer(int $userId): array
  {
    $stmt = $this->database->getConnection()->prepare(
      'SELECT c.id AS compra_id, c.estado, c.total, c.creado_en, c.estado_pago, c.envio_estado, c.envio_costo, c.envio_tracking, c.mp_preference_id, i.id AS compra_item_id, i.producto_id, i.nombre_producto, i.nombre_vendedor, i.nombre_emprendimiento, i.precio_unitario, i.cantidad, i.producto_unidad, r.id AS resena_id FROM compras c LEFT JOIN compra_items i ON i.compra_id = c.id LEFT JOIN producto_resenas r ON r.compra_item_id = i.id WHERE c.usuario_id = :usuario_id ORDER BY c.id DESC, i.id ASC'
    );
    $stmt->execute(['usuario_id' => $userId]);

    return $stmt->fetchAll();
  }

  public function reviewableItem(int $itemId, int $userId): array|false
  {
    $stmt = $this->database->getConnection()->prepare(
      "SELECT i.id, i.producto_id, i.vendedor_id, c.id AS compra_id FROM compra_items i INNER JOIN compras c ON c.id = i.compra_id WHERE i.id = :id AND c.usuario_id = :usuario_id AND c.estado = 'entregado' AND i.producto_id IS NOT NULL"
    );
    $stmt->execute(['id' => $itemId, 'usuario_id' => $userId]);

    return $stmt->fetch();
  }

  public function saveReview(array $item, int $userId, int $score, string $comment): string
  {
    $pdo = $this->database->getConnection();
    try {
      $insert = $pdo->prepare(
        'INSERT INTO producto_resenas (compra_item_id, producto_id, comprador_id, vendedor_id, puntaje, comentario) VALUES (:compra_item_id, :producto_id, :comprador_id, :vendedor_id, :puntaje, :comentario)'
      );
      $insert->execute([
        'compra_item_id' => (int) $item['id'],
        'producto_id' => (int) $item['producto_id'],
        'comprador_id' => $userId,
        'vendedor_id' => $item['vendedor_id'] === null ? null : (int) $item['vendedor_id'],
        'puntaje' => $score,
        'comentario' => $comment,
      ]);
      if ($item['vendedor_id'] !== null) {
        $pdo->prepare(
          "INSERT INTO notificaciones (usuario_id, tipo, mensaje, enlace) VALUES (:usuario_id, 'resena', :mensaje, '/mis-productos')"
        )->execute([
          'usuario_id' => (int) $item['vendedor_id'],
          'mensaje' => 'Recibiste una opinión verificada sobre una venta.',
        ]);
      }

      return 'created';
    } catch (PDOException $exception) {
      if (($exception->errorInfo[1] ?? null) === 1062) {
        return 'duplicate';
      }
      throw $exception;
    }
  }

  public function salesForSeller(int $sellerId): array
  {
    $stmt = $this->database->getConnection()->prepare(
      'SELECT c.id, c.estado, c.total, c.creado_en, c.estado_pago, c.mp_preference_id, c.envio_estado, c.envio_costo, c.envio_tracking, c.destino_nombre, c.destino_direccion, c.destino_localidad, c.destino_provincia, c.destino_codigo_postal, c.destino_telefono, u.nombre AS comprador, GROUP_CONCAT(CONCAT(i.nombre_emprendimiento, \' · \', i.nombre_producto, \' × \', i.cantidad, \' \', i.producto_unidad) ORDER BY i.id SEPARATOR \', \') AS productos FROM compras c INNER JOIN compra_items i ON i.compra_id = c.id INNER JOIN usuarios u ON u.id = c.usuario_id WHERE i.vendedor_id = :vendedor_id GROUP BY c.id ORDER BY c.id DESC'
    );
    $stmt->execute(['vendedor_id' => $sellerId]);

    return $stmt->fetchAll();
  }

  public function quoteShipping(int $orderId, int $sellerId, float $shippingCost): string
  {
    $pdo = $this->database->getConnection();
    $pdo->beginTransaction();

    try {
      $orderQuery = $pdo->prepare(
        "SELECT c.id, c.usuario_id, c.estado, c.total FROM compras c WHERE c.id = :id AND c.estado = 'pendiente_envio' AND EXISTS (SELECT 1 FROM compra_items i WHERE i.compra_id = c.id AND i.vendedor_id = :vendedor_id) FOR UPDATE"
      );
      $orderQuery->execute(['id' => $orderId, 'vendedor_id' => $sellerId]);
      $order = $orderQuery->fetch();
      if ($order === false) {
        $pdo->rollBack();
        return 'not_found';
      }

      $update = $pdo->prepare(
        "UPDATE compras SET envio_costo = :envio_costo, total = total + :envio_total, estado = 'pendiente_pago', envio_estado = 'cotizado_manual' WHERE id = :id"
      );
      $formattedCost = number_format($shippingCost, 2, '.', '');
      $update->execute([
        'envio_costo' => $formattedCost,
        'envio_total' => $formattedCost,
        'id' => (int) $order['id'],
      ]);
      $pdo->prepare(
        "INSERT INTO notificaciones (usuario_id, tipo, mensaje, enlace) VALUES (:usuario_id, 'envio', :mensaje, '/mis-compras')"
      )->execute([
        'usuario_id' => (int) $order['usuario_id'],
        'mensaje' => 'El vendedor agregó la cotización manual del envío al pedido #' . (int) $order['id'] . '.',
      ]);
      $pdo->commit();

      return 'quoted';
    } catch (Throwable $exception) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      throw $exception;
    }
  }

  /**
   * @param callable(array): ?array $resolveTransition
   */
  public function transitionSellerOrder(int $orderId, int $sellerId, callable $resolveTransition): array
  {
    $pdo = $this->database->getConnection();
    $pdo->beginTransaction();

    try {
      $query = $pdo->prepare(
        'SELECT c.id, c.usuario_id, c.estado, c.estado_pago, c.mp_preference_id FROM compras c WHERE c.id = :id AND EXISTS (SELECT 1 FROM compra_items i WHERE i.compra_id = c.id AND i.vendedor_id = :vendedor_id) FOR UPDATE'
      );
      $query->execute(['id' => $orderId, 'vendedor_id' => $sellerId]);
      $order = $query->fetch();
      if ($order === false) {
        $pdo->rollBack();
        return ['outcome' => 'not_found'];
      }

      $transition = $resolveTransition($order);
      if ($transition === null) {
        $pdo->rollBack();
        return ['outcome' => 'invalid_state'];
      }
      if ($transition['order_state'] === 'cancelado') {
        $itemQuery = $pdo->prepare(
          'SELECT producto_id, cantidad FROM compra_items WHERE compra_id = :compra_id AND producto_id IS NOT NULL FOR UPDATE'
        );
        $itemQuery->execute(['compra_id' => (int) $order['id']]);
        $restoreStock = $pdo->prepare('UPDATE productos SET stock = stock + :cantidad WHERE id = :id');
        foreach ($itemQuery->fetchAll() as $item) {
          $restoreStock->execute([
            'cantidad' => (int) $item['cantidad'],
            'id' => (int) $item['producto_id'],
          ]);
        }
        $pdo->prepare("UPDATE compras SET estado = 'cancelado', envio_estado = 'cancelado' WHERE id = :id")
          ->execute(['id' => (int) $order['id']]);
      } else {
        $update = $pdo->prepare(
          'UPDATE compras SET estado = :estado, envio_estado = :envio_estado, envio_tracking = COALESCE(:tracking, envio_tracking) WHERE id = :id'
        );
        $update->execute([
          'estado' => $transition['order_state'],
          'envio_estado' => $transition['shipping_state'],
          'tracking' => $transition['tracking'],
          'id' => (int) $order['id'],
        ]);
      }

      $pdo->prepare(
        "INSERT INTO notificaciones (usuario_id, tipo, mensaje, enlace) VALUES (:usuario_id, 'pedido', :mensaje, '/mis-compras')"
      )->execute([
        'usuario_id' => (int) $order['usuario_id'],
        'mensaje' => 'El pedido #' . (int) $order['id'] . ' cambió a ' . $transition['order_state'] . '.',
      ]);
      $pdo->commit();

      return ['outcome' => 'updated'];
    } catch (Throwable $exception) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      throw $exception;
    }
  }

  public function paymentOrder(int $orderId, int $userId): array|false
  {
    $stmt = $this->database->getConnection()->prepare(
      "SELECT id, total, mp_preference_id, mp_init_point FROM compras WHERE id = :id AND usuario_id = :usuario_id AND estado = 'pendiente_pago' AND estado_pago <> 'aprobado' AND envio_costo IS NOT NULL"
    );
    $stmt->execute(['id' => $orderId, 'usuario_id' => $userId]);

    return $stmt->fetch();
  }

  public function paymentItems(int $orderId): array
  {
    $stmt = $this->database->getConnection()->prepare(
      'SELECT nombre_producto, precio_unitario, cantidad FROM compra_items WHERE compra_id = :id'
    );
    $stmt->execute(['id' => $orderId]);

    return $stmt->fetchAll();
  }

  public function savePaymentPreference(int $orderId, string $preferenceId, string $initPoint): void
  {
    $this->database->getConnection()->prepare(
      'UPDATE compras SET mp_preference_id = :preference, mp_init_point = :init_point WHERE id = :id'
    )->execute([
      'preference' => $preferenceId,
      'init_point' => $initPoint,
      'id' => $orderId,
    ]);
  }
}
