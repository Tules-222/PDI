<?php

declare(strict_types=1);

final class AdminRepository
{
  public function __construct(
    private Database $database
  ) {
  }

  public function dashboardData(): array
  {
    $pdo = $this->database->getConnection();
    $products = $pdo->query(
      "SELECT p.id, p.nombre, p.precio, p.descripcion, p.categoria, p.creado_en, p.usuario_id, p.motivo_revision, u.nombre AS vendedor FROM productos p LEFT JOIN usuarios u ON u.id = p.usuario_id WHERE p.estado = 'pendiente' ORDER BY p.creado_en ASC"
    )->fetchAll();
    return [
      'productos' => $products,
      'usuarios' => $pdo->query(
        'SELECT id, nombre, gmail, telefono, direccion, estado FROM usuarios ORDER BY id DESC'
      )->fetchAll(),
      'reportes' => $pdo->query(
        "SELECT r.id, r.producto_id, r.usuario_id, r.motivo, r.detalle, r.creado_en, p.nombre AS producto, p.estado AS estado_producto, u.nombre AS reportante FROM producto_reportes r INNER JOIN productos p ON p.id = r.producto_id LEFT JOIN usuarios u ON u.id = r.usuario_id WHERE r.estado = 'pendiente' ORDER BY r.creado_en ASC LIMIT 100"
      )->fetchAll(),
      'reportesUsuarios' => $pdo->query(
        "SELECT r.id, r.usuario_reportado_id, r.usuario_reportante_id, r.motivo, r.detalle, r.creado_en, objetivo.nombre AS cuenta, objetivo.estado AS estado_cuenta, reportante.nombre AS reportante FROM usuario_reportes r INNER JOIN usuarios objetivo ON objetivo.id = r.usuario_reportado_id LEFT JOIN usuarios reportante ON reportante.id = r.usuario_reportante_id WHERE r.estado = 'pendiente' ORDER BY r.creado_en ASC LIMIT 100"
      )->fetchAll(),
    ];
  }

  public function conversations(): array
  {
    return $this->database->getConnection()->query(
      'SELECT c.id, c.creado_en, c.actualizado_en, b.nombre AS comprador, v.nombre AS vendedor, e.nombre AS emprendimiento, p.nombre AS producto, (SELECT COUNT(*) FROM mensajes m WHERE m.conversacion_id = c.id) AS cantidad_mensajes FROM conversaciones c INNER JOIN usuarios b ON b.id = c.comprador_id INNER JOIN usuarios v ON v.id = c.vendedor_id LEFT JOIN emprendimientos e ON e.id = c.emprendimiento_id LEFT JOIN productos p ON p.id = c.producto_id ORDER BY c.actualizado_en DESC, c.id DESC LIMIT 200'
    )->fetchAll();
  }

  public function conversationExists(int $id): bool
  {
    $stmt = $this->database->getConnection()->prepare('SELECT id FROM conversaciones WHERE id = :id');
    $stmt->execute(['id' => $id]);
    return $stmt->fetchColumn() !== false;
  }

  public function recordConversationAccess(int $id, string $fingerprint, string $reason): void
  {
    $this->transaction(function (PDO $pdo) use ($id, $fingerprint, $reason): void {
      $stmt = $pdo->prepare(
        "INSERT INTO admin_conversacion_auditoria (conversacion_id, admin_actor, session_fingerprint, motivo) VALUES (:conversacion_id, 'admin_pin_compartido', :session_fingerprint, :motivo)"
      );
      $stmt->execute([
        'conversacion_id' => $id,
        'session_fingerprint' => $fingerprint,
        'motivo' => $reason,
      ]);
      $this->recordEvent($pdo, 'consulta_conversacion', 'conversacion', $id, $reason);
    });
  }

  public function conversation(int $id): array|false
  {
    $pdo = $this->database->getConnection();
    $stmt = $pdo->prepare(
      'SELECT c.id, b.nombre AS comprador, v.nombre AS vendedor, e.nombre AS emprendimiento, p.nombre AS producto FROM conversaciones c INNER JOIN usuarios b ON b.id = c.comprador_id INNER JOIN usuarios v ON v.id = c.vendedor_id LEFT JOIN emprendimientos e ON e.id = c.emprendimiento_id LEFT JOIN productos p ON p.id = c.producto_id WHERE c.id = :id'
    );
    $stmt->execute(['id' => $id]);
    $conversation = $stmt->fetch();
    if ($conversation === false) {
      return false;
    }

    $messages = $pdo->prepare(
      'SELECT m.contenido, m.creado_en, u.nombre AS remitente FROM mensajes m INNER JOIN usuarios u ON u.id = m.remitente_id WHERE m.conversacion_id = :conversacion_id ORDER BY m.id DESC LIMIT 200'
    );
    $messages->execute(['conversacion_id' => $id]);

    return ['conversacion' => $conversation, 'mensajes' => array_reverse($messages->fetchAll())];
  }

  public function offers(): array
  {
    return $this->database->getConnection()->query(
      "SELECT p.id, p.nombre, p.precio, p.oferta_precio, p.oferta_inicio, p.oferta_fin, p.oferta_motivo_revision, u.nombre AS vendedor, e.nombre AS emprendimiento FROM productos p INNER JOIN usuarios u ON u.id = p.usuario_id INNER JOIN emprendimientos e ON e.id = p.emprendimiento_id WHERE p.oferta_estado = 'pendiente' ORDER BY p.oferta_inicio ASC, p.id ASC LIMIT 100"
    )->fetchAll();
  }

  public function reviewOffer(int $id, string $action, string $reason): string
  {
    return $this->transaction(function (PDO $pdo) use ($id, $action, $reason): string {
      $check = $pdo->prepare(
        "SELECT p.precio, p.oferta_precio, p.oferta_inicio, p.oferta_fin, p.oferta_fin > UTC_TIMESTAMP() AS oferta_no_vencida, p.estado, e.estado AS emprendimiento_estado FROM productos p INNER JOIN emprendimientos e ON e.id = p.emprendimiento_id WHERE p.id = :id AND p.oferta_estado = 'pendiente' FOR UPDATE"
      );
      $check->execute(['id' => $id]);
      $offer = $check->fetch();
      if ($offer === false) {
        return 'not_pending';
      }

      if (
        $action === 'aprobar'
        && (
          (float) $offer['oferta_precio'] <= 0
          || (float) $offer['oferta_precio'] >= (float) $offer['precio']
          || !(bool) $offer['oferta_no_vencida']
          || $offer['estado'] !== 'aprobado'
          || $offer['emprendimiento_estado'] !== 'activo'
        )
      ) {
        return 'unavailable';
      }

      $approved = $action === 'aprobar';
      $pdo->prepare(
        'UPDATE productos SET oferta_estado = :estado, oferta_motivo_revision = :motivo WHERE id = :id'
      )->execute([
        'estado' => $approved ? 'aprobada' : 'rechazada',
        'motivo' => $approved ? null : $reason,
        'id' => $id,
      ]);
      $this->recordEvent(
        $pdo,
        $approved ? 'aprobar_oferta' : 'rechazar_oferta',
        'producto',
        $id,
        $approved ? 'Oferta aprobada.' : 'Motivo de rechazo: ' . $reason
      );
      return 'updated';
    });
  }

  public function auditEntries(array $filters): array
  {
    $conditions = [];
    $parameters = [];
    if ($filters['desde'] !== '') {
      $conditions[] = 'creado_en >= :desde';
      $parameters['desde'] = $filters['desde'] . ' 00:00:00';
    }
    if ($filters['hasta'] !== '') {
      $conditions[] = 'creado_en < DATE_ADD(:hasta, INTERVAL 1 DAY)';
      $parameters['hasta'] = $filters['hasta'] . ' 00:00:00';
    }
    foreach (['actor', 'entidad', 'accion'] as $field) {
      if ($filters[$field] !== '') {
        $conditions[] = $field . ' = :' . $field;
        $parameters[$field] = $filters[$field];
      }
    }
    $where = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);
    $stmt = $this->database->getConnection()->prepare(
      'SELECT id, actor, accion, entidad, entidad_id, detalle, creado_en FROM admin_auditoria'
      . $where . ' ORDER BY id DESC LIMIT 200'
    );
    $stmt->execute($parameters);
    return $stmt->fetchAll();
  }

  public function purchase(int $id, string $reason): array|false
  {
    $pdo = $this->database->getConnection();
    $this->recordEvent($pdo, 'consulta_historial', 'compra', $id, $reason);
    $purchaseQuery = $pdo->prepare(
      'SELECT c.id, c.estado, c.estado_pago, c.total, c.moneda, c.creado_en, c.envio_estado, c.envio_costo, c.envio_tracking, u.nombre AS comprador FROM compras c INNER JOIN usuarios u ON u.id = c.usuario_id WHERE c.id = :id'
    );
    $purchaseQuery->execute(['id' => $id]);
    $purchase = $purchaseQuery->fetch();
    if ($purchase === false) {
      return false;
    }

    $items = $pdo->prepare(
      'SELECT nombre_producto, nombre_emprendimiento, nombre_vendedor, precio_unitario, cantidad, producto_unidad FROM compra_items WHERE compra_id = :compra_id ORDER BY id ASC'
    );
    $items->execute(['compra_id' => $id]);
    return ['compra' => $purchase, 'items' => $items->fetchAll()];
  }

  public function moderateProduct(int $id, string $state, ?string $reason): string
  {
    return $this->transaction(function (PDO $pdo) use ($id, $state, $reason): string {
      $stmt = $pdo->prepare(
        'UPDATE productos SET estado = :estado, motivo_revision = :motivo WHERE id = :id AND estado = \'pendiente\''
      );
      $stmt->execute(['estado' => $state, 'motivo' => $reason, 'id' => $id]);
      if ($stmt->rowCount() > 0) {
        $this->recordEvent(
          $pdo,
          $state === 'aprobado' ? 'aprobar' : 'rechazar',
          'producto',
          $id,
          $state === 'aprobado' ? 'Publicación aprobada.' : (string) $reason
        );
      }
      return $stmt->rowCount() > 0 ? 'updated' : 'no_change';
    });
  }

  public function productHasImages(int $id): bool
  {
    $stmt = $this->database->getConnection()->prepare(
      'SELECT 1 FROM producto_imagenes WHERE producto_id = :producto_id LIMIT 1'
    );
    $stmt->execute(['producto_id' => $id]);
    return $stmt->fetchColumn() !== false;
  }

  public function resolveProductReport(int $id, string $action, string $reason): string
  {
    return $this->transaction(function (PDO $pdo) use ($id, $action, $reason): string {
      $report = $pdo->prepare("SELECT id, producto_id FROM producto_reportes WHERE id = :id AND estado = 'pendiente' FOR UPDATE");
      $report->execute(['id' => $id]);
      $entry = $report->fetch();
      if ($entry === false) {
        return 'not_pending';
      }

      if ($action === 'retirar') {
        $product = $pdo->prepare('SELECT estado FROM productos WHERE id = :id FOR UPDATE');
        $product->execute(['id' => (int) $entry['producto_id']]);
        if ($product->fetchColumn() !== 'aprobado') {
          return 'not_approved';
        }
      }

      $pdo->prepare("UPDATE producto_reportes SET estado = 'resuelto' WHERE id = :id")->execute(['id' => $id]);
      if ($action === 'retirar') {
        $pdo->prepare(
          "UPDATE productos SET estado = 'rechazado', motivo_revision = :motivo WHERE id = :id AND estado = 'aprobado'"
        )->execute(['id' => (int) $entry['producto_id'], 'motivo' => $reason]);
      }
      $this->recordEvent(
        $pdo,
        $action === 'retirar' ? 'retirar_por_reporte' : 'descartar_reporte',
        'producto_reporte',
        $id,
        $action === 'retirar'
          ? 'Se retiró la publicación #' . (int) $entry['producto_id'] . '. Motivo: ' . $reason
          : 'Reporte revisado; no se retiró la publicación.'
      );
      return 'resolved';
    });
  }

  public function resolveUserReport(int $id, string $action, string $reason): string
  {
    return $this->transaction(function (PDO $pdo) use ($id, $action, $reason): string {
      $report = $pdo->prepare(
        "SELECT r.usuario_reportado_id, u.estado FROM usuario_reportes r INNER JOIN usuarios u ON u.id = r.usuario_reportado_id WHERE r.id = :id AND r.estado = 'pendiente' FOR UPDATE"
      );
      $report->execute(['id' => $id]);
      $entry = $report->fetch();
      if ($entry === false) {
        return 'not_pending';
      }

      $accountId = (int) $entry['usuario_reportado_id'];
      $accountBlocked = false;
      if ($action === 'bloquear' && $entry['estado'] === 'activo') {
        $blockAccount = $pdo->prepare("UPDATE usuarios SET estado = 'bloqueado' WHERE id = :id AND estado = 'activo'");
        $blockAccount->execute(['id' => $accountId]);
        $accountBlocked = $blockAccount->rowCount() > 0;
      }
      $pdo->prepare("UPDATE usuario_reportes SET estado = 'resuelto' WHERE id = :id AND estado = 'pendiente'")
        ->execute(['id' => $id]);
      $this->recordEvent(
        $pdo,
        $accountBlocked ? 'bloquear_por_reporte' : ($action === 'bloquear' ? 'revisar_reporte_cuenta' : 'descartar_reporte'),
        'usuario_reporte',
        $id,
        $accountBlocked
          ? 'Cuenta #' . $accountId . ' bloqueada por reporte. Motivo: ' . $reason
          : ($action === 'bloquear'
            ? 'Reporte resuelto; la cuenta ya no estaba activa y no se aplicó un nuevo bloqueo.'
            : 'Reporte de cuenta revisado; no se aplicó una medida.')
      );
      return $accountBlocked ? 'blocked' : 'resolved';
    });
  }

  public function updateUser(int $id, array $user): string
  {
    $pdo = $this->database->getConnection();
    $check = $pdo->prepare('SELECT id FROM usuarios WHERE gmail = :gmail AND id <> :id');
    $check->execute(['gmail' => $user['gmail'], 'id' => $id]);
    if ($check->fetchColumn() !== false) {
      return 'duplicate_email';
    }

    return $this->transaction(function (PDO $pdo) use ($id, $user): string {
      $update = $pdo->prepare(
        "UPDATE usuarios SET nombre = :nombre, gmail = :gmail, telefono = :telefono, direccion = :direccion WHERE id = :id AND estado <> 'eliminado'"
      );
      $update->execute([...$user, 'id' => $id]);
      if ($update->rowCount() > 0) {
        $this->recordEvent($pdo, 'editar_usuario', 'usuario', $id, 'Se actualizaron datos de la cuenta.');
      }
      return $update->rowCount() > 0 ? 'updated' : 'no_change';
    });
  }

  public function changeUserState(int $id, string $state, string $reason): string
  {
    return $this->transaction(function (PDO $pdo) use ($id, $state, $reason): string {
      $account = $pdo->prepare('SELECT estado FROM usuarios WHERE id = :id FOR UPDATE');
      $account->execute(['id' => $id]);
      $currentState = $account->fetchColumn();
      if ($currentState === false || $currentState === 'eliminado') {
        return 'unavailable';
      }
      if ($currentState === $state) {
        return 'same_state';
      }

      $update = $pdo->prepare('UPDATE usuarios SET estado = :estado WHERE id = :id');
      $update->execute(['estado' => $state, 'id' => $id]);
      if ($update->rowCount() > 0) {
        $this->recordEvent(
          $pdo,
          $state === 'bloqueado' ? 'bloquear_usuario' : 'reactivar_usuario',
          'usuario',
          $id,
          ($state === 'bloqueado' ? 'Cuenta bloqueada. Motivo: ' : 'Cuenta reactivada. Motivo: ') . $reason
        );
      }
      return $update->rowCount() > 0 ? 'updated' : 'no_change';
    });
  }

  public function deleteUser(int $id, string $reason): array
  {
    return $this->transaction(function (PDO $pdo) use ($id, $reason): array {
      $account = $pdo->prepare('SELECT estado FROM usuarios WHERE id = :id FOR UPDATE');
      $account->execute(['id' => $id]);
      $accountState = $account->fetchColumn();
      if ($accountState === false || $accountState === 'eliminado') {
        return ['status' => 'unavailable', 'images' => []];
      }

      $productQuery = $pdo->prepare('SELECT id FROM productos WHERE usuario_id = :usuario_id');
      $productQuery->execute(['usuario_id' => $id]);
      $productIds = array_map('intval', $productQuery->fetchAll(PDO::FETCH_COLUMN));
      $images = [];
      if ($productIds !== []) {
        $placeholders = implode(',', array_fill(0, count($productIds), '?'));
        $imageQuery = $pdo->prepare("SELECT ruta FROM producto_imagenes WHERE producto_id IN ($placeholders)");
        $imageQuery->execute($productIds);
        $images = $imageQuery->fetchAll();
        $removeProducts = $pdo->prepare("DELETE FROM productos WHERE id IN ($placeholders)");
        $removeProducts->execute($productIds);
      }

      $pdo->prepare('DELETE FROM carrito_items WHERE usuario_id = :id')->execute(['id' => $id]);
      $pdo->prepare("UPDATE emprendimientos SET estado = 'inactivo' WHERE usuario_id = :id")->execute(['id' => $id]);
      $removeAccount = $pdo->prepare(
        "UPDATE usuarios SET nombre = 'Cuenta eliminada', gmail = :gmail, telefono = '', direccion = '', localidad = NULL, provincia = NULL, codigo_postal = NULL, descripcion_vendedor = NULL, password_hash = NULL, estado = 'eliminado' WHERE id = :id AND estado <> 'eliminado'"
      );
      $removeAccount->execute(['gmail' => 'eliminado-' . $id . '@cuentas.invalid', 'id' => $id]);
      $deleted = $removeAccount->rowCount() > 0;
      $this->recordEvent(
        $pdo,
        'eliminar_usuario',
        'usuario',
        $id,
        'Cuenta anonimizada; productos retirados y pedidos históricos conservados. Motivo: ' . $reason
      );
      return [
        'status' => $deleted ? 'deleted' : 'unavailable',
        'images' => $deleted ? $images : [],
      ];
    });
  }

  private function transaction(callable $operation): mixed
  {
    $pdo = $this->database->getConnection();
    $pdo->beginTransaction();
    try {
      $result = $operation($pdo);
      if (is_string($result) && in_array($result, ['not_pending', 'unavailable', 'not_approved'], true)) {
        $pdo->rollBack();
      } else {
        $pdo->commit();
      }
      return $result;
    } catch (Throwable $exception) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      throw $exception;
    }
  }

  private function recordEvent(
    PDO $pdo,
    string $action,
    string $entity,
    ?int $entityId,
    string $detail
  ): void {
    AuditRepository::recordEvent(
      $pdo,
      mb_substr($action, 0, 40),
      mb_substr($entity, 0, 40),
      $entityId,
      mb_substr($detail, 0, 500),
      mb_substr('admin_pin_compartido', 0, 100)
    );
  }

}
