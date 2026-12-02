<?php

declare(strict_types=1);

function catalogOrderBy(string $sort): string
{
  return match ($sort) {
    'precio_asc' => ' ORDER BY ' . currentProductPriceSql('p') . ' ASC, p.id DESC',
    'precio_desc' => ' ORDER BY ' . currentProductPriceSql('p') . ' DESC, p.id DESC',
    'nombre' => ' ORDER BY nombre ASC, id DESC',
    'mas_vendidos' => " ORDER BY (SELECT COALESCE(SUM(ci.cantidad), 0) FROM compra_items ci INNER JOIN compras c ON c.id = ci.compra_id WHERE ci.producto_id = p.id AND c.estado_pago = 'aprobado' AND c.estado = 'entregado' AND c.creado_en >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 90 DAY)) DESC, p.id DESC",
    default => ' ORDER BY creado_en DESC, id DESC',
  };
}

function productOfferActiveSql(string $alias = 'p'): string
{
  return "({$alias}.oferta_estado = 'aprobada' AND {$alias}.oferta_precio IS NOT NULL AND {$alias}.oferta_inicio <= UTC_TIMESTAMP() AND {$alias}.oferta_fin > UTC_TIMESTAMP() AND {$alias}.oferta_precio < {$alias}.precio)";
}

function currentProductPriceSql(string $alias = 'p'): string
{
  return 'CASE WHEN ' . productOfferActiveSql($alias) . " THEN {$alias}.oferta_precio ELSE {$alias}.precio END";
}

final class ProductRepository
{
  public function __construct(private Database $database)
  {
  }

  public function imagePathsForProduct(int $productId): array
  {
    return self::imagePaths($this->database->getConnection(), $productId);
  }

  public function imageRowsForProductIds(array $productIds): array
  {
    return self::imageRowsForProducts($this->database->getConnection(), $productIds);
  }

  public function insertImagesForProduct(int $productId, array $images): void
  {
    self::insertImages($this->database->getConnection(), $productId, $images);
  }

  public function publicationCountsForUser(int $userId): array|false
  {
    return self::publicationCounts($this->database->getConnection(), $userId);
  }

  public function catalogNames(): array
  {
    return $this->database->getConnection()->query(
      "SELECT DISTINCT p.nombre FROM productos p INNER JOIN emprendimientos e ON e.id = p.emprendimiento_id INNER JOIN usuarios u ON u.id = e.usuario_id WHERE p.estado = 'aprobado' AND e.estado = 'activo' AND u.estado = 'activo' ORDER BY p.nombre LIMIT 200"
    )->fetchAll(PDO::FETCH_COLUMN);
  }

  /**
   * @param array<string, int|string> $filters
   * @return array{products: array, total: int}
   */
  public function searchCatalog(
    array $filters,
    string $sort,
    int $perPage,
    int $page
  ): array {
    $conditions = [
      "p.estado = 'aprobado'",
      "EXISTS (SELECT 1 FROM emprendimientos e INNER JOIN usuarios u ON u.id = e.usuario_id WHERE e.id = p.emprendimiento_id AND e.estado = 'activo' AND u.estado = 'activo')",
    ];
    $parameters = [];
    foreach ($filters as $key => $value) {
      if (str_starts_with($key, 'search_')) {
        $nameParameter = $key . '_name';
        $descriptionParameter = $key . '_description';
        $categoryParameter = $key . '_category';
        $conditions[] = "(LOWER(nombre) LIKE :$nameParameter OR LOWER(descripcion) LIKE :$descriptionParameter OR LOWER(categoria) LIKE :$categoryParameter)";
        $parameters[$nameParameter] = $value;
        $parameters[$descriptionParameter] = $value;
        $parameters[$categoryParameter] = $value;
        continue;
      }

      if ($key === 'category') {
        $conditions[] = 'categoria = :category';
        $parameters[$key] = $value;
      } elseif ($key === 'minimum_price') {
        $conditions[] = currentProductPriceSql('p') . ' >= :minimum_price';
        $parameters[$key] = $value;
      } elseif ($key === 'maximum_price') {
        $conditions[] = currentProductPriceSql('p') . ' <= :maximum_price';
        $parameters[$key] = $value;
      }
    }

    $where = ' WHERE ' . implode(' AND ', $conditions);
    $pdo = $this->database->getConnection();
    $count = $pdo->prepare('SELECT COUNT(*) FROM productos p' . $where);
    $count->execute($parameters);
    $total = (int) $count->fetchColumn();

    $stmt = $pdo->prepare(
      'SELECT p.id, p.nombre, p.precio AS precio_original, ' . currentProductPriceSql('p') . ' AS precio, ' . productOfferActiveSql('p') . ' AS oferta_vigente, p.oferta_precio, p.oferta_fin, p.descripcion, p.usuario_id, p.emprendimiento_id, p.categoria, p.condicion, p.unidad, p.cantidad_minima, p.stock, COALESCE(r.promedio, 0) AS promedio_resenas, COALESCE(r.cantidad, 0) AS cantidad_resenas FROM productos p LEFT JOIN (SELECT producto_id, AVG(puntaje) AS promedio, COUNT(*) AS cantidad FROM producto_resenas GROUP BY producto_id) r ON r.producto_id = p.id'
      . $where . catalogOrderBy($sort) . ' LIMIT :limit OFFSET :offset'
    );
    foreach ($parameters as $key => $value) {
      $stmt->bindValue(':' . $key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', ($page - 1) * $perPage, PDO::PARAM_INT);
    $stmt->execute();

    return ['products' => $stmt->fetchAll(), 'total' => $total];
  }

  /**
   * @param array<int, int> $productIds
   * @return array<int, int>
   */
  public function favoriteProductIds(int $userId, array $productIds): array
  {
    if ($productIds === []) {
      return [];
    }
    $placeholders = implode(',', array_fill(0, count($productIds), '?'));
    $favorites = $this->database->getConnection()->prepare(
      "SELECT producto_id FROM producto_favoritos WHERE usuario_id = ? AND producto_id IN ($placeholders)"
    );
    $favorites->execute([$userId, ...$productIds]);

    return array_map('intval', $favorites->fetchAll(PDO::FETCH_COLUMN));
  }

  public static function imagePaths(PDO $pdo, int $productId): array
  {
    $stmt = $pdo->prepare(
      'SELECT ruta FROM producto_imagenes WHERE producto_id = :producto_id ORDER BY orden ASC'
    );
    $stmt->execute(['producto_id' => $productId]);

    return $stmt->fetchAll(PDO::FETCH_COLUMN);
  }

  /**
   * @param array<int, int> $productIds
   * @return array<int, array{producto_id: int|string, ruta: string}>
   */
  public static function imageRowsForProducts(PDO $pdo, array $productIds): array
  {
    if ($productIds === []) {
      return [];
    }

    $placeholders = [];
    $parameters = [];
    foreach ($productIds as $index => $productId) {
      $placeholder = 'product_' . $index;
      $placeholders[] = ':' . $placeholder;
      $parameters[$placeholder] = $productId;
    }

    $stmt = $pdo->prepare(
      'SELECT producto_id, ruta FROM producto_imagenes WHERE producto_id IN ('
      . implode(', ', $placeholders)
      . ') ORDER BY orden ASC'
    );
    $stmt->execute($parameters);

    return $stmt->fetchAll();
  }

  /**
   * @param array<int, array{ruta?: string}> $images
   */
  public static function insertImages(PDO $pdo, int $productId, array $images): void
  {
    $stmt = $pdo->prepare(
      'INSERT INTO producto_imagenes (producto_id, orden, ruta) VALUES (:producto_id, :orden, :ruta)'
    );
    foreach ($images as $index => $image) {
      $stmt->execute([
        'producto_id' => $productId,
        'orden' => $index,
        'ruta' => $image['ruta'],
      ]);
    }
  }

  /**
   * @return array{last_hour: int|string, last_day: int|string}|false
   */
  public static function publicationCounts(PDO $pdo, int $userId): array|false
  {
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $hourInterval = $driver === 'pgsql' ? "INTERVAL '1 hour'" : 'INTERVAL 1 HOUR';
    $dayInterval = $driver === 'pgsql' ? "INTERVAL '1 day'" : 'INTERVAL 1 DAY';
    $stmt = $pdo->prepare(
      'SELECT '
      . '(SELECT COUNT(*) FROM productos WHERE usuario_id = :hour_user AND creado_en >= CURRENT_TIMESTAMP - '
      . $hourInterval
      . ') AS last_hour, '
      . '(SELECT COUNT(*) FROM productos WHERE usuario_id = :day_user AND creado_en >= CURRENT_TIMESTAMP - '
      . $dayInterval
      . ') AS last_day'
    );
    $stmt->execute(['hour_user' => $userId, 'day_user' => $userId]);

    return $stmt->fetch();
  }
}
