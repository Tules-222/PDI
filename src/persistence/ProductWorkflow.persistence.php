<?php

declare(strict_types=1);

final class ProductWorkflowRepository
{
  public function __construct(private Database $database)
  {
  }

  public function activeStoresForUser(int $userId): array
  {
    $stmt = $this->database->getConnection()->prepare(
      "SELECT id, nombre FROM emprendimientos WHERE usuario_id = :usuario_id AND estado = 'activo' ORDER BY nombre"
    );
    $stmt->execute(['usuario_id' => $userId]);

    return $stmt->fetchAll();
  }

  public function editableProduct(int $productId, int $userId): array|false
  {
    $stmt = $this->database->getConnection()->prepare(
      'SELECT id, nombre, precio, descripcion, categoria, condicion, unidad, cantidad_minima, stock, motivo_revision, emprendimiento_id FROM productos WHERE id = :id AND usuario_id = :usuario_id'
    );
    $stmt->execute(['id' => $productId, 'usuario_id' => $userId]);

    return $stmt->fetch();
  }

  public function imagePathsForProduct(int $productId): array
  {
    return ProductRepository::imagePaths($this->database->getConnection(), $productId);
  }

  public function productDetails(int $productId, ?int $userId): array|false
  {
    $pdo = $this->database->getConnection();
    $stmt = $pdo->prepare(
      'SELECT p.id, p.nombre, p.precio AS precio_original, ' . currentProductPriceSql('p') . ' AS precio, ' . productOfferActiveSql('p') . ' AS oferta_vigente, p.oferta_fin, p.oferta_precio, p.descripcion, p.usuario_id, p.emprendimiento_id, p.categoria, p.estado, p.motivo_revision, p.condicion, p.unidad, p.cantidad_minima, p.stock, e.nombre AS vendedor_nombre, e.localidad AS vendedor_localidad, e.provincia AS vendedor_provincia, e.descripcion AS descripcion_vendedor, e.estado AS emprendimiento_estado, u.estado AS vendedor_estado FROM productos p LEFT JOIN emprendimientos e ON e.id = p.emprendimiento_id LEFT JOIN usuarios u ON u.id = p.usuario_id WHERE p.id = :id'
    );
    $stmt->execute(['id' => $productId]);
    $product = $stmt->fetch();
    if ($product === false) {
      return false;
    }

    $rating = $pdo->prepare('SELECT AVG(puntaje) AS promedio, COUNT(*) AS cantidad FROM producto_resenas WHERE producto_id = :producto_id');
    $rating->execute(['producto_id' => $productId]);
    $product['resenas'] = $rating->fetch() ?: ['promedio' => null, 'cantidad' => 0];
    $reviews = $pdo->prepare(
      'SELECT r.puntaje, r.comentario, r.creado_en, u.nombre AS comprador FROM producto_resenas r LEFT JOIN usuarios u ON u.id = r.comprador_id WHERE r.producto_id = :producto_id ORDER BY r.creado_en DESC LIMIT 10'
    );
    $reviews->execute(['producto_id' => $productId]);
    $product['ultimas_resenas'] = $reviews->fetchAll();
    $product['is_favorite'] = false;
    if ($userId !== null) {
      $favorite = $pdo->prepare('SELECT 1 FROM producto_favoritos WHERE usuario_id = :usuario_id AND producto_id = :producto_id');
      $favorite->execute(['usuario_id' => $userId, 'producto_id' => $productId]);
      $product['is_favorite'] = $favorite->fetchColumn() !== false;
    }

    return $product;
  }

  public function favoritesForUser(int $userId): array
  {
    $pdo = $this->database->getConnection();
    $query = $pdo->prepare(
      "SELECT p.id, p.usuario_id, p.nombre, p.precio AS precio_original, " . currentProductPriceSql('p') . " AS precio, " . productOfferActiveSql('p') . " AS oferta_vigente, p.oferta_fin, p.descripcion, p.categoria, p.condicion, p.unidad, p.cantidad_minima, p.stock FROM producto_favoritos f INNER JOIN productos p ON p.id = f.producto_id INNER JOIN emprendimientos e ON e.id = p.emprendimiento_id WHERE f.usuario_id = :usuario_id AND p.estado = 'aprobado' AND e.estado = 'activo' ORDER BY f.creado_en DESC"
    );
    $query->execute(['usuario_id' => $userId]);
    $products = $query->fetchAll();
    if ($products !== []) {
      $ids = array_map(static fn(array $product): int => (int) $product['id'], $products);
      $images = ProductRepository::imageRowsForProducts($pdo, $ids);
      foreach ($products as &$product) {
        $product['imagenes'] = [];
        foreach ($images as $image) {
          if ((int) $image['producto_id'] === (int) $product['id']) {
            $product['imagenes'][] = ['ruta' => (string) $image['ruta'], 'url' => (string) $image['ruta']];
          }
        }
      }
      unset($product);
    }

    return $products;
  }

  public function report(int $productId, int $userId, string $reason, string $detail): string
  {
    $pdo = $this->database->getConnection();
    $product = $pdo->prepare("SELECT p.id FROM productos p INNER JOIN emprendimientos e ON e.id = p.emprendimiento_id WHERE p.id = :id AND p.estado = 'aprobado' AND e.estado = 'activo'");
    $product->execute(['id' => $productId]);
    if ($product->fetchColumn() === false) {
      return 'not_found';
    }

    $existing = $pdo->prepare("SELECT id FROM producto_reportes WHERE producto_id = :producto_id AND usuario_id = :usuario_id AND estado = 'pendiente'");
    $existing->execute(['producto_id' => $productId, 'usuario_id' => $userId]);
    if ($existing->fetchColumn() !== false) {
      return 'duplicate';
    }

    $pdo->beginTransaction();
    try {
      $insert = $pdo->prepare(
        'INSERT INTO producto_reportes (producto_id, usuario_id, motivo, detalle) VALUES (:producto_id, :usuario_id, :motivo, :detalle)'
      );
      $insert->execute([
        'producto_id' => $productId,
        'usuario_id' => $userId,
        'motivo' => $reason,
        'detalle' => $detail,
      ]);
      $this->recordAudit($pdo, 'reportar_producto', 'producto_reporte', (int) $pdo->lastInsertId(), 'Se recibió un reporte de publicación.', 'usuario:' . $userId);
      $pdo->prepare('UPDATE productos SET reportes = reportes + 1 WHERE id = :id')->execute(['id' => $productId]);
      $pdo->commit();
    } catch (Throwable $exception) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      throw $exception;
    }

    return 'success';
  }

  public function toggleFavorite(int $productId, int $userId): string
  {
    $pdo = $this->database->getConnection();
    $check = $pdo->prepare("SELECT p.id FROM productos p INNER JOIN emprendimientos e ON e.id = p.emprendimiento_id WHERE p.id = :id AND p.estado = 'aprobado' AND e.estado = 'activo'");
    $check->execute(['id' => $productId]);
    if ($check->fetchColumn() === false) {
      return 'not_found';
    }
    $delete = $pdo->prepare('DELETE FROM producto_favoritos WHERE usuario_id = :usuario_id AND producto_id = :producto_id');
    $delete->execute(['usuario_id' => $userId, 'producto_id' => $productId]);
    if ($delete->rowCount() > 0) {
      return 'removed';
    }
    $insert = $pdo->prepare('INSERT INTO producto_favoritos (usuario_id, producto_id) VALUES (:usuario_id, :producto_id)');
    $insert->execute(['usuario_id' => $userId, 'producto_id' => $productId]);

    return 'added';
  }

  /**
   * @param array<string, string> $product
   * @param array<int, array{ruta: string, url: string}> $images
   */
  public function publish(int $userId, int $storeId, array $product, array $images): string
  {
    $pdo = $this->database->getConnection();
    $pdo->beginTransaction();
    try {
      $accountLock = $pdo->prepare('SELECT id FROM usuarios WHERE id = :id FOR UPDATE');
      $accountLock->execute(['id' => $userId]);
      if ($accountLock->fetchColumn() === false) {
        $pdo->rollBack();
        return 'missing_user';
      }

      $storeLock = $pdo->prepare(
        "SELECT id FROM emprendimientos WHERE id = :id AND usuario_id = :usuario_id AND estado = 'activo' FOR UPDATE"
      );
      $storeLock->execute(['id' => $storeId, 'usuario_id' => $userId]);
      if ($storeLock->fetchColumn() === false) {
        $pdo->rollBack();
        return 'store_unavailable';
      }

      $counts = ProductRepository::publicationCounts($pdo, $userId);
      if ($counts === false || (int) $counts['last_hour'] >= 5 || (int) $counts['last_day'] >= 20) {
        $pdo->rollBack();
        return 'limit';
      }

      $duplicate = $pdo->prepare(
        'SELECT id FROM productos WHERE emprendimiento_id = :emprendimiento_id AND LOWER(nombre) = LOWER(:nombre)'
      );
      $duplicate->execute(['emprendimiento_id' => $storeId, 'nombre' => $product['nombre']]);
      if ($duplicate->fetchColumn() !== false) {
        $pdo->rollBack();
        return 'duplicate';
      }

      $stmt = $pdo->prepare(
        "INSERT INTO productos (nombre, precio, descripcion, categoria, condicion, unidad, cantidad_minima, stock, usuario_id, emprendimiento_id, estado, busquedas) VALUES (:nombre, :precio, :descripcion, :categoria, :condicion, :unidad, :cantidad_minima, :stock, :usuario_id, :emprendimiento_id, 'pendiente', 0)"
      );
      $stmt->execute([...$product, 'usuario_id' => $userId, 'emprendimiento_id' => $storeId]);
      $productId = (int) $pdo->lastInsertId();
      ProductRepository::insertImages($pdo, $productId, $images);
      $this->recordAudit($pdo, 'publicar_producto', 'producto', $productId, 'El producto se envió a revisión.', 'usuario:' . $userId);
      $pdo->commit();

      return 'success';
    } catch (Throwable $exception) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      throw $exception;
    }
  }

  public function hasOwnedProduct(int $productId, int $userId): bool
  {
    $stmt = $this->database->getConnection()->prepare(
      'SELECT id FROM productos WHERE id = :id AND usuario_id = :usuario_id'
    );
    $stmt->execute(['id' => $productId, 'usuario_id' => $userId]);

    return $stmt->fetchColumn() !== false;
  }

  public function hasActiveStore(int $storeId, int $userId): bool
  {
    $stmt = $this->database->getConnection()->prepare(
      "SELECT id FROM emprendimientos WHERE id = :id AND usuario_id = :usuario_id AND estado = 'activo'"
    );
    $stmt->execute(['id' => $storeId, 'usuario_id' => $userId]);

    return $stmt->fetchColumn() !== false;
  }

  /**
   * @param array<string, string> $product
   * @param array<int, string> $removePaths
   * @param array<int, array{ruta?: string}> $images
   */
  public function updateProduct(int $productId, int $userId, int $storeId, array $product, array $removePaths, array $images): string
  {
    $pdo = $this->database->getConnection();
    $pdo->beginTransaction();
    try {
      $storeLock = $pdo->prepare(
        "SELECT id FROM emprendimientos WHERE id = :id AND usuario_id = :usuario_id AND estado = 'activo' FOR UPDATE"
      );
      $storeLock->execute(['id' => $storeId, 'usuario_id' => $userId]);
      if ($storeLock->fetchColumn() === false) {
        $pdo->rollBack();
        return 'store_unavailable';
      }

      $duplicate = $pdo->prepare(
        'SELECT id FROM productos WHERE emprendimiento_id = :emprendimiento_id AND LOWER(nombre) = LOWER(:nombre) AND id <> :id'
      );
      $duplicate->execute(['emprendimiento_id' => $storeId, 'nombre' => $product['nombre'], 'id' => $productId]);
      if ($duplicate->fetchColumn() !== false) {
        $pdo->rollBack();
        return 'duplicate';
      }

      $stmt = $pdo->prepare(
        "UPDATE productos SET nombre = :nombre, precio = :precio, descripcion = :descripcion, categoria = :categoria, condicion = :condicion, unidad = :unidad, cantidad_minima = :cantidad_minima, stock = :stock, emprendimiento_id = :emprendimiento_id, estado = 'pendiente', motivo_revision = NULL, oferta_estado = 'desactivada', oferta_motivo_revision = NULL WHERE id = :id AND usuario_id = :usuario_id"
      );
      $stmt->execute([...$product, 'id' => $productId, 'usuario_id' => $userId, 'emprendimiento_id' => $storeId]);
      if ($removePaths !== [] || $images !== []) {
        $pdo->prepare('DELETE FROM producto_imagenes WHERE producto_id = :producto_id')
          ->execute(['producto_id' => $productId]);
        ProductRepository::insertImages($pdo, $productId, $images);
      }
      $this->recordAudit($pdo, 'editar_producto', 'producto', $productId, 'El vendedor actualizó el producto; quedó pendiente de revisión.', 'usuario:' . $userId);
      $pdo->commit();

      return 'success';
    } catch (Throwable $exception) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      throw $exception;
    }
  }

  public function deleteProduct(int $productId, int $userId): bool
  {
    $pdo = $this->database->getConnection();
    $stmt = $pdo->prepare('DELETE FROM productos WHERE id = :id AND usuario_id = :usuario_id');
    $stmt->execute(['id' => $productId, 'usuario_id' => $userId]);
    if ($stmt->rowCount() === 0) {
      return false;
    }
    $this->recordAudit($pdo, 'eliminar_producto', 'producto', $productId, 'El vendedor eliminó su publicación.', 'usuario:' . $userId);

    return true;
  }

  public function deactivateOffer(int $productId, int $userId): bool
  {
    $pdo = $this->database->getConnection();
    $stmt = $pdo->prepare(
      "UPDATE productos SET oferta_estado = 'desactivada' WHERE id = :id AND usuario_id = :usuario_id AND oferta_estado IN ('pendiente', 'aprobada')"
    );
    $stmt->execute(['id' => $productId, 'usuario_id' => $userId]);
    if ($stmt->rowCount() > 0) {
      $this->recordAudit($pdo, 'desactivar_oferta', 'producto', $productId, 'El vendedor desactivó una oferta.', 'usuario:' . $userId);
      return true;
    }

    return false;
  }

  public function productForOffer(int $productId, int $userId): array|false
  {
    $stmt = $this->database->getConnection()->prepare(
      'SELECT p.precio, p.estado, e.estado AS emprendimiento_estado FROM productos p INNER JOIN emprendimientos e ON e.id = p.emprendimiento_id WHERE p.id = :id AND p.usuario_id = :usuario_id'
    );
    $stmt->execute(['id' => $productId, 'usuario_id' => $userId]);

    return $stmt->fetch();
  }

  public function saveOffer(int $productId, int $userId, string $price, string $start, string $end): void
  {
    $pdo = $this->database->getConnection();
    $stmt = $pdo->prepare(
      "UPDATE productos SET oferta_precio = :precio, oferta_inicio = :inicio, oferta_fin = :fin, oferta_estado = 'pendiente', oferta_motivo_revision = NULL WHERE id = :id AND usuario_id = :usuario_id"
    );
    $stmt->execute([
      'precio' => $price,
      'inicio' => $start,
      'fin' => $end,
      'id' => $productId,
      'usuario_id' => $userId,
    ]);
    $this->recordAudit($pdo, 'proponer_oferta', 'producto', $productId, 'El vendedor propuso una oferta pendiente de aprobación.', 'usuario:' . $userId);
  }

  private function recordAudit(
    PDO $pdo,
    string $action,
    string $entity,
    ?int $entityId,
    string $detail,
    string $actor
  ): void {
    AuditRepository::recordEvent(
      $pdo,
      mb_substr($action, 0, 40),
      mb_substr($entity, 0, 40),
      $entityId,
      mb_substr($detail, 0, 500),
      mb_substr($actor, 0, 100)
    );
  }
}
