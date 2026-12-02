<?php

declare(strict_types=1);

final class StoreRepository
{
  public function __construct(private Database $database)
  {
  }

  public function search(string $search, string $category): array
  {
    $conditions = ["e.estado = 'activo'", "u.estado = 'activo'"];
    $parameters = [];
    if ($category !== '') {
      $conditions[] = 'e.rubro = :rubro';
      $parameters['rubro'] = $category;
    }

    $searchTerms = preg_split('/\s+/u', $search, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    foreach ($searchTerms as $index => $searchTerm) {
      $parameterNames = [];
      foreach (['nombre', 'descripcion', 'localidad', 'provincia'] as $field) {
        $parameter = 'busqueda_' . $field . '_' . $index;
        $parameterNames[] = ':' . $parameter;
        $parameters[$parameter] = '%' . addcslashes(mb_strtolower($searchTerm), '\\%_') . '%';
      }
      $conditions[] = '(LOWER(e.nombre) LIKE ' . $parameterNames[0]
        . ' OR LOWER(e.descripcion) LIKE ' . $parameterNames[1]
        . ' OR LOWER(e.localidad) LIKE ' . $parameterNames[2]
        . ' OR LOWER(e.provincia) LIKE ' . $parameterNames[3] . ')';
    }

    $query = $this->database->getConnection()->prepare(
      "SELECT e.id, e.nombre, e.descripcion, e.localidad, e.provincia, e.logo_path, e.banner_path, e.color_primario, e.color_secundario, e.rubro, COUNT(p.id) AS productos FROM emprendimientos e INNER JOIN usuarios u ON u.id = e.usuario_id LEFT JOIN productos p ON p.emprendimiento_id = e.id AND p.estado = 'aprobado' WHERE "
      . implode(' AND ', $conditions)
      . ' GROUP BY e.id ORDER BY e.nombre ASC LIMIT 48'
    );
    $query->execute($parameters);

    return $query->fetchAll();
  }

  public function create(int $userId, array $store, ?string $logoPath, ?string $bannerPath): string
  {
    $pdo = $this->database->getConnection();
    $pdo->beginTransaction();
    try {
      $stmt = $pdo->prepare(
        "INSERT INTO emprendimientos (usuario_id, nombre, descripcion, rubro, localidad, provincia, estado, logo_path, banner_path, color_primario, color_secundario) VALUES (:usuario_id, :nombre, :descripcion, :rubro, :localidad, :provincia, 'activo', :logo_path, :banner_path, :color_primario, :color_secundario)"
      );
      $stmt->execute([
        'usuario_id' => $userId,
        ...$store,
        'logo_path' => $logoPath,
        'banner_path' => $bannerPath,
      ]);
      $storeId = (int) $pdo->lastInsertId();
      AuditRepository::recordEvent(
        $pdo,
        'crear_emprendimiento',
        'emprendimiento',
        $storeId,
        'Se creó un emprendimiento.',
        'usuario:' . $userId
      );
      $pdo->commit();

      return 'created';
    } catch (PDOException $exception) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      if (($exception->errorInfo[1] ?? null) === 1062) {
        return 'duplicate';
      }
      throw $exception;
    } catch (Throwable $exception) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      throw $exception;
    }
  }

  public function ownedStore(int $storeId, int $userId): array|false
  {
    $stmt = $this->database->getConnection()->prepare(
      'SELECT id, nombre, descripcion, rubro, localidad, provincia, estado, logo_path, banner_path, color_primario, color_secundario FROM emprendimientos WHERE id = :id AND usuario_id = :usuario_id'
    );
    $stmt->execute(['id' => $storeId, 'usuario_id' => $userId]);

    return $stmt->fetch();
  }

  public function updateOwned(
    int $storeId,
    int $userId,
    array $store,
    ?string $logoPath,
    ?string $bannerPath
  ): array {
    $pdo = $this->database->getConnection();
    $pdo->beginTransaction();
    try {
      $currentQuery = $pdo->prepare(
        'SELECT logo_path, banner_path FROM emprendimientos WHERE id = :id AND usuario_id = :usuario_id FOR UPDATE'
      );
      $currentQuery->execute(['id' => $storeId, 'usuario_id' => $userId]);
      $current = $currentQuery->fetch();
      if ($current === false) {
        $pdo->rollBack();
        return ['status' => 'missing'];
      }

      $oldImages = [];
      if ($current['logo_path'] !== $logoPath && is_string($current['logo_path'])) {
        $oldImages[] = $current['logo_path'];
      }
      if ($current['banner_path'] !== $bannerPath && is_string($current['banner_path'])) {
        $oldImages[] = $current['banner_path'];
      }
      $stmt = $pdo->prepare(
        'UPDATE emprendimientos SET nombre = :nombre, descripcion = :descripcion, rubro = :rubro, localidad = :localidad, provincia = :provincia, logo_path = :logo_path, banner_path = :banner_path, color_primario = :color_primario, color_secundario = :color_secundario WHERE id = :id AND usuario_id = :usuario_id'
      );
      $stmt->execute([
        ...$store,
        'logo_path' => $logoPath,
        'banner_path' => $bannerPath,
        'id' => $storeId,
        'usuario_id' => $userId,
      ]);
      $changed = $stmt->rowCount() > 0;
      if ($changed) {
        AuditRepository::recordEvent(
          $pdo,
          'editar_emprendimiento',
          'emprendimiento',
          $storeId,
          'Se actualizaron los datos comerciales.',
          'usuario:' . $userId
        );
      }
      $pdo->commit();

      return [
        'status' => 'updated',
        'changed' => $changed,
        'old_images' => $changed ? $oldImages : [],
      ];
    } catch (PDOException $exception) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      if (($exception->errorInfo[1] ?? null) === 1062) {
        return ['status' => 'duplicate'];
      }
      throw $exception;
    } catch (Throwable $exception) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      throw $exception;
    }
  }

  public function setState(int $storeId, int $userId, string $state): bool
  {
    $pdo = $this->database->getConnection();
    $stmt = $pdo->prepare(
      'UPDATE emprendimientos SET estado = :estado WHERE id = :id AND usuario_id = :usuario_id'
    );
    $stmt->execute([
      'estado' => $state,
      'id' => $storeId,
      'usuario_id' => $userId,
    ]);
    $changed = $stmt->rowCount() > 0;
    if ($changed) {
      AuditRepository::recordEvent(
        $pdo,
        $state === 'activo' ? 'reactivar_emprendimiento' : 'pausar_emprendimiento',
        'emprendimiento',
        $storeId,
        $state === 'activo' ? 'Se reactivó el emprendimiento.' : 'Se pausó el emprendimiento.',
        'usuario:' . $userId
      );
    }

    return $changed;
  }

  public function followedBy(int $userId): array
  {
    $stmt = $this->database->getConnection()->prepare(
      "SELECT e.id, e.nombre, e.descripcion, e.rubro, e.localidad, e.provincia, e.banner_path, e.logo_path, e.color_primario, e.color_secundario, COUNT(DISTINCT p.id) AS productos FROM emprendimiento_seguidores s INNER JOIN emprendimientos e ON e.id = s.emprendimiento_id INNER JOIN usuarios u ON u.id = e.usuario_id LEFT JOIN productos p ON p.emprendimiento_id = e.id AND p.estado = 'aprobado' WHERE s.usuario_id = :usuario_id AND e.estado = 'activo' AND u.estado = 'activo' GROUP BY e.id ORDER BY e.nombre ASC"
    );
    $stmt->execute(['usuario_id' => $userId]);

    return $stmt->fetchAll();
  }

  public function follow(int $storeId, int $userId): string
  {
    $pdo = $this->database->getConnection();
    $store = $pdo->prepare(
      "SELECT usuario_id FROM emprendimientos WHERE id = :id AND estado = 'activo'"
    );
    $store->execute(['id' => $storeId]);
    $ownerId = $store->fetchColumn();
    if ($ownerId === false) {
      return 'missing';
    }
    if ((int) $ownerId === $userId) {
      return 'self';
    }

    try {
      $pdo->prepare(
        'INSERT INTO emprendimiento_seguidores (usuario_id, emprendimiento_id) VALUES (:usuario_id, :emprendimiento_id)'
      )->execute(['usuario_id' => $userId, 'emprendimiento_id' => $storeId]);
      return 'followed';
    } catch (PDOException $exception) {
      if (($exception->errorInfo[1] ?? null) === 1062) {
        return 'already_following';
      }
      throw $exception;
    }
  }

  public function unfollow(int $storeId, int $userId): string
  {
    $store = $this->database->getConnection()->prepare(
      "SELECT usuario_id FROM emprendimientos WHERE id = :id AND estado = 'activo'"
    );
    $store->execute(['id' => $storeId]);
    $ownerId = $store->fetchColumn();
    if ($ownerId === false) {
      return 'missing';
    }
    if ((int) $ownerId === $userId) {
      return 'self';
    }

    $this->database->getConnection()->prepare(
      'DELETE FROM emprendimiento_seguidores WHERE usuario_id = :usuario_id AND emprendimiento_id = :emprendimiento_id'
    )->execute(['usuario_id' => $userId, 'emprendimiento_id' => $storeId]);

    return 'unfollowed';
  }

  public function profile(int $storeId, ?int $viewerId): array|false
  {
    $pdo = $this->database->getConnection();
    $storeQuery = $pdo->prepare(
      "SELECT e.id, e.usuario_id, e.nombre, e.descripcion, e.rubro, e.localidad, e.provincia, e.logo_path, e.banner_path, e.color_primario, e.color_secundario, u.nombre AS vendedor_nombre FROM emprendimientos e INNER JOIN usuarios u ON u.id = e.usuario_id WHERE e.id = :id AND e.estado = 'activo' AND u.estado = 'activo'"
    );
    $storeQuery->execute(['id' => $storeId]);
    $store = $storeQuery->fetch();
    if ($store === false) {
      return false;
    }

    $productsQuery = $pdo->prepare(
      "SELECT p.id, p.usuario_id, p.nombre, p.precio AS precio_original, "
      . currentProductPriceSql('p')
      . " AS precio, "
      . productOfferActiveSql('p')
      . " AS oferta_vigente, p.oferta_fin, p.descripcion, p.categoria, p.condicion, p.unidad, p.cantidad_minima, p.stock, COALESCE(r.promedio, 0) AS promedio_resenas, COALESCE(r.cantidad, 0) AS cantidad_resenas FROM productos p LEFT JOIN (SELECT producto_id, AVG(puntaje) AS promedio, COUNT(*) AS cantidad FROM producto_resenas GROUP BY producto_id) r ON r.producto_id = p.id WHERE p.emprendimiento_id = :emprendimiento_id AND p.estado = 'aprobado' ORDER BY p.id DESC LIMIT 48"
    );
    $productsQuery->execute(['emprendimiento_id' => $storeId]);
    $products = $productsQuery->fetchAll();
    $favoriteProductIds = [];
    if ($viewerId !== null && $products !== []) {
      $productIds = array_map(static fn(array $product): int => (int) $product['id'], $products);
      $placeholders = implode(',', array_fill(0, count($productIds), '?'));
      $favoritesQuery = $pdo->prepare(
        "SELECT producto_id FROM producto_favoritos WHERE usuario_id = ? AND producto_id IN ($placeholders)"
      );
      $favoritesQuery->execute([$viewerId, ...$productIds]);
      $favoriteProductIds = array_map('intval', $favoritesQuery->fetchAll(PDO::FETCH_COLUMN));
    }

    $ratingQuery = $pdo->prepare(
      'SELECT AVG(puntaje) AS promedio, COUNT(*) AS cantidad FROM producto_resenas WHERE vendedor_id = :vendedor_id'
    );
    $ratingQuery->execute(['vendedor_id' => $store['usuario_id']]);
    $followersQuery = $pdo->prepare(
      'SELECT COUNT(*) FROM emprendimiento_seguidores WHERE emprendimiento_id = :emprendimiento_id'
    );
    $followersQuery->execute(['emprendimiento_id' => $storeId]);
    $isFollowing = false;
    if ($viewerId !== null) {
      $followingQuery = $pdo->prepare(
        'SELECT 1 FROM emprendimiento_seguidores WHERE usuario_id = :usuario_id AND emprendimiento_id = :emprendimiento_id'
      );
      $followingQuery->execute([
        'usuario_id' => $viewerId,
        'emprendimiento_id' => $storeId,
      ]);
      $isFollowing = $followingQuery->fetchColumn() !== false;
    }

    return [
      'store' => $store,
      'products' => $products,
      'favoriteProductIds' => $favoriteProductIds,
      'sellerRating' => $ratingQuery->fetch() ?: ['promedio' => null, 'cantidad' => 0],
      'followerCount' => (int) $followersQuery->fetchColumn(),
      'isFollowing' => $isFollowing,
    ];
  }
}
