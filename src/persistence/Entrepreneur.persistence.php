<?php

declare(strict_types=1);

final class EntrepreneurRepository
{
  public function __construct(private Database $database)
  {
  }

  public function summaryForUser(int $userId): array
  {
    $pdo = $this->database->getConnection();
    $products = $pdo->prepare(
      "SELECT COUNT(*) AS productos, COALESCE(SUM(estado = 'aprobado'), 0) AS publicados, COALESCE(SUM(estado = 'pendiente'), 0) AS pendientes FROM productos WHERE usuario_id = :usuario_id"
    );
    $products->execute(['usuario_id' => $userId]);
    $summary = $products->fetch() ?: [
      'productos' => 0,
      'publicados' => 0,
      'pendientes' => 0,
    ];
    $stores = $pdo->prepare('SELECT COUNT(*) FROM emprendimientos WHERE usuario_id = :usuario_id');
    $stores->execute(['usuario_id' => $userId]);
    $summary['emprendimientos'] = (int) $stores->fetchColumn();

    return $summary;
  }

  public function activateForUser(int $userId): string
  {
    $pdo = $this->database->getConnection();
    $pdo->beginTransaction();
    try {
      $account = $pdo->prepare(
        'SELECT nombre, localidad, provincia FROM usuarios WHERE id = :id AND estado = \'activo\' FOR UPDATE'
      );
      $account->execute(['id' => $userId]);
      $profile = $account->fetch();
      if ($profile === false) {
        $pdo->rollBack();
        return 'inactive';
      }

      $pdo->prepare("UPDATE usuarios SET rol = 'emprendedor' WHERE id = :id")
        ->execute(['id' => $userId]);
      $store = $pdo->prepare('SELECT id FROM emprendimientos WHERE usuario_id = :usuario_id LIMIT 1');
      $store->execute(['usuario_id' => $userId]);
      if ($store->fetchColumn() === false) {
        $createStore = $pdo->prepare(
          "INSERT INTO emprendimientos (usuario_id, nombre, localidad, provincia, estado) VALUES (:usuario_id, :nombre, :localidad, :provincia, 'activo')"
        );
        $createStore->execute([
          'usuario_id' => $userId,
          'nombre' => mb_substr('Emprendimiento de ' . $profile['nombre'], 0, 255),
          'localidad' => $profile['localidad'] !== '' ? $profile['localidad'] : null,
          'provincia' => $profile['provincia'] !== '' ? $profile['provincia'] : null,
        ]);
      }
      $pdo->commit();
      return 'activated';
    } catch (Throwable $exception) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      throw $exception;
    }
  }

  public function performanceForUser(int $userId): array
  {
    $pdo = $this->database->getConnection();
    $sales = $pdo->prepare(
      "SELECT COUNT(DISTINCT CASE WHEN c.estado_pago = 'aprobado' THEN c.id END) AS pedidos_pagados, COUNT(DISTINCT CASE WHEN c.estado_pago = 'aprobado' AND c.estado = 'entregado' THEN c.id END) AS pedidos_entregados, COALESCE(SUM(CASE WHEN c.estado_pago = 'aprobado' THEN i.cantidad ELSE 0 END), 0) AS unidades_pagadas, COALESCE(SUM(CASE WHEN c.estado_pago = 'aprobado' THEN i.precio_unitario * i.cantidad ELSE 0 END), 0) AS importe_bruto_pagado FROM compra_items i INNER JOIN compras c ON c.id = i.compra_id WHERE i.vendedor_id = :vendedor_id"
    );
    $sales->execute(['vendedor_id' => $userId]);
    $followers = $pdo->prepare(
      'SELECT COUNT(DISTINCT s.usuario_id) FROM emprendimiento_seguidores s INNER JOIN emprendimientos e ON e.id = s.emprendimiento_id WHERE e.usuario_id = :usuario_id'
    );
    $followers->execute(['usuario_id' => $userId]);
    $products = $pdo->prepare(
      "SELECT COUNT(*) FROM productos p INNER JOIN emprendimientos e ON e.id = p.emprendimiento_id WHERE p.usuario_id = :usuario_id AND p.estado = 'aprobado' AND e.estado = 'activo'"
    );
    $products->execute(['usuario_id' => $userId]);

    return [
      'metricas' => $sales->fetch() ?: [],
      'seguidores' => (int) $followers->fetchColumn(),
      'productosAprobados' => (int) $products->fetchColumn(),
    ];
  }
}
