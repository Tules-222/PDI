<?php

declare(strict_types=1);

final class CartRepository
{
  public function __construct(private Database $database)
  {
  }

  public function productForAdd(int $productId): array|false
  {
    $stmt = $this->database->getConnection()->prepare(
      "SELECT p.id, p.usuario_id FROM productos p INNER JOIN emprendimientos e ON e.id = p.emprendimiento_id INNER JOIN usuarios u ON u.id = p.usuario_id WHERE p.id = :id AND p.estado = 'aprobado' AND e.estado = 'activo' AND u.estado = 'activo'"
    );
    $stmt->execute(['id' => $productId]);

    return $stmt->fetch();
  }

  public function productLimitsForAdd(int $productId): array|false
  {
    $stmt = $this->database->getConnection()->prepare(
      "SELECT p.precio, p.cantidad_minima, p.stock FROM productos p INNER JOIN emprendimientos e ON e.id = p.emprendimiento_id WHERE p.id = :id AND e.estado = 'activo'"
    );
    $stmt->execute(['id' => $productId]);

    return $stmt->fetch();
  }

  public function quantityForProduct(int $userId, int $productId): int
  {
    $stmt = $this->database->getConnection()->prepare(
      'SELECT cantidad FROM carrito_items WHERE usuario_id = :usuario_id AND producto_id = :producto_id'
    );
    $stmt->execute(['usuario_id' => $userId, 'producto_id' => $productId]);

    return (int) ($stmt->fetchColumn() ?: 0);
  }

  public function addProduct(int $userId, int $productId, int $quantity): void
  {
    $stmt = $this->database->getConnection()->prepare(
      'INSERT INTO carrito_items (usuario_id, producto_id, cantidad) VALUES (:usuario_id, :producto_id, :cantidad) ON DUPLICATE KEY UPDATE cantidad = cantidad + VALUES(cantidad)'
    );
    $stmt->execute([
      'usuario_id' => $userId,
      'producto_id' => $productId,
      'cantidad' => $quantity,
    ]);
  }

  public function itemsForUser(int $userId): array
  {
    $stmt = $this->database->getConnection()->prepare(
      'SELECT c.id, c.cantidad, p.id AS producto_id, p.usuario_id AS vendedor_id, p.nombre, '
      . currentProductPriceSql('p') . ' AS precio, p.precio AS precio_original, '
      . productOfferActiveSql('p') . ' AS oferta_vigente, p.descripcion, p.estado, p.stock, p.cantidad_minima, p.unidad, e.estado AS emprendimiento_estado, u.estado AS vendedor_estado, (SELECT pi.ruta FROM producto_imagenes pi WHERE pi.producto_id = p.id ORDER BY pi.orden ASC LIMIT 1) AS imagen_url FROM carrito_items c INNER JOIN productos p ON p.id = c.producto_id LEFT JOIN emprendimientos e ON e.id = p.emprendimiento_id INNER JOIN usuarios u ON u.id = p.usuario_id WHERE c.usuario_id = :usuario_id ORDER BY c.id DESC'
    );
    $stmt->execute(['usuario_id' => $userId]);

    return $stmt->fetchAll();
  }

  public function limitsForCartItem(int $itemId, int $userId): array|false
  {
    $stmt = $this->database->getConnection()->prepare(
      'SELECT p.stock, p.cantidad_minima FROM carrito_items c INNER JOIN productos p ON p.id = c.producto_id WHERE c.id = :id AND c.usuario_id = :usuario_id'
    );
    $stmt->execute(['id' => $itemId, 'usuario_id' => $userId]);

    return $stmt->fetch();
  }

  public function updateQuantity(int $itemId, int $userId, int $quantity): void
  {
    $stmt = $this->database->getConnection()->prepare(
      'UPDATE carrito_items SET cantidad = :cantidad WHERE id = :id AND usuario_id = :usuario_id'
    );
    $stmt->execute(['cantidad' => $quantity, 'id' => $itemId, 'usuario_id' => $userId]);
  }

  public function removeItem(int $itemId, int $userId): void
  {
    $stmt = $this->database->getConnection()->prepare(
      'DELETE FROM carrito_items WHERE id = :id AND usuario_id = :usuario_id'
    );
    $stmt->execute(['id' => $itemId, 'usuario_id' => $userId]);
  }
}
