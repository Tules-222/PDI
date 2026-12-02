<?php

declare(strict_types=1);

final class ConversationRepository
{
  public function __construct(private Database $database)
  {
  }

  public function listForUser(int $userId): array
  {
    $stmt = $this->database->getConnection()->prepare(
      'SELECT c.id, c.actualizado_en, e.nombre AS emprendimiento, p.nombre AS producto, CASE WHEN c.comprador_id = :usuario_comprador THEN v.nombre ELSE b.nombre END AS interlocutor, (SELECT m.contenido FROM mensajes m WHERE m.conversacion_id = c.id ORDER BY m.id DESC LIMIT 1) AS ultimo_mensaje, (SELECT m.remitente_id FROM mensajes m WHERE m.conversacion_id = c.id ORDER BY m.id DESC LIMIT 1) AS ultimo_remitente_id, (SELECT COUNT(*) FROM mensajes m WHERE m.conversacion_id = c.id AND m.remitente_id <> :usuario_no_leido AND m.leido_en IS NULL) AS no_leidos FROM conversaciones c INNER JOIN usuarios b ON b.id = c.comprador_id INNER JOIN usuarios v ON v.id = c.vendedor_id LEFT JOIN emprendimientos e ON e.id = c.emprendimiento_id LEFT JOIN productos p ON p.id = c.producto_id WHERE c.comprador_id = :comprador_id OR c.vendedor_id = :vendedor_id ORDER BY c.actualizado_en DESC, c.id DESC'
    );
    $stmt->execute([
      'usuario_comprador' => $userId,
      'usuario_no_leido' => $userId,
      'comprador_id' => $userId,
      'vendedor_id' => $userId,
    ]);

    return $stmt->fetchAll();
  }

  public function productTarget(int $productId): array|false
  {
    $stmt = $this->database->getConnection()->prepare(
      "SELECT p.id, p.usuario_id AS vendedor_id, p.emprendimiento_id, e.nombre AS emprendimiento, e.estado AS emprendimiento_estado, u.estado AS vendedor_estado FROM productos p INNER JOIN emprendimientos e ON e.id = p.emprendimiento_id INNER JOIN usuarios u ON u.id = p.usuario_id WHERE p.id = :id AND p.estado = 'aprobado'"
    );
    $stmt->execute(['id' => $productId]);

    return $stmt->fetch();
  }

  public function storeTarget(int $storeId): array|false
  {
    $stmt = $this->database->getConnection()->prepare(
      'SELECT NULL AS id, e.usuario_id AS vendedor_id, e.id AS emprendimiento_id, e.nombre AS emprendimiento, e.estado AS emprendimiento_estado, u.estado AS vendedor_estado FROM emprendimientos e INNER JOIN usuarios u ON u.id = e.usuario_id WHERE e.id = :id'
    );
    $stmt->execute(['id' => $storeId]);

    return $stmt->fetch();
  }

  public function findOrCreate(int $buyerId, array $target): int
  {
    $pdo = $this->database->getConnection();
    if ($target['id'] !== null) {
      $existing = $pdo->prepare(
        'SELECT id FROM conversaciones WHERE comprador_id = :comprador_id AND vendedor_id = :vendedor_id AND producto_id = :producto_id ORDER BY id DESC LIMIT 1'
      );
      $existing->execute([
        'comprador_id' => $buyerId,
        'vendedor_id' => $target['vendedor_id'],
        'producto_id' => $target['id'],
      ]);
    } else {
      $existing = $pdo->prepare(
        'SELECT id FROM conversaciones WHERE comprador_id = :comprador_id AND vendedor_id = :vendedor_id AND emprendimiento_id = :emprendimiento_id AND producto_id IS NULL ORDER BY id DESC LIMIT 1'
      );
      $existing->execute([
        'comprador_id' => $buyerId,
        'vendedor_id' => $target['vendedor_id'],
        'emprendimiento_id' => $target['emprendimiento_id'],
      ]);
    }

    $conversationId = $existing->fetchColumn();
    if ($conversationId !== false) {
      return (int) $conversationId;
    }

    $insert = $pdo->prepare(
      'INSERT INTO conversaciones (comprador_id, vendedor_id, emprendimiento_id, producto_id) VALUES (:comprador_id, :vendedor_id, :emprendimiento_id, :producto_id)'
    );
    $insert->execute([
      'comprador_id' => $buyerId,
      'vendedor_id' => $target['vendedor_id'],
      'emprendimiento_id' => $target['emprendimiento_id'],
      'producto_id' => $target['id'],
    ]);

    return (int) $pdo->lastInsertId();
  }

  public function conversationForUser(int $conversationId, int $userId): array|false
  {
    $stmt = $this->database->getConnection()->prepare(
      'SELECT c.id, c.comprador_id, c.vendedor_id, c.actualizado_en, e.nombre AS emprendimiento, p.nombre AS producto, CASE WHEN c.comprador_id = :usuario_contacto THEN v.nombre ELSE b.nombre END AS interlocutor FROM conversaciones c INNER JOIN usuarios b ON b.id = c.comprador_id INNER JOIN usuarios v ON v.id = c.vendedor_id LEFT JOIN emprendimientos e ON e.id = c.emprendimiento_id LEFT JOIN productos p ON p.id = c.producto_id WHERE c.id = :id AND (c.comprador_id = :comprador_id OR c.vendedor_id = :vendedor_id)'
    );
    $stmt->execute([
      'usuario_contacto' => $userId,
      'id' => $conversationId,
      'comprador_id' => $userId,
      'vendedor_id' => $userId,
    ]);

    return $stmt->fetch();
  }

  public function messagesForConversation(int $conversationId): array
  {
    $stmt = $this->database->getConnection()->prepare(
      'SELECT id, remitente_id, contenido, creado_en, leido_en FROM mensajes WHERE conversacion_id = :conversacion_id ORDER BY id DESC LIMIT 100'
    );
    $stmt->execute(['conversacion_id' => $conversationId]);

    return array_reverse($stmt->fetchAll());
  }

  public function markMessagesRead(int $conversationId, int $userId): void
  {
    $this->database->getConnection()->prepare(
      'UPDATE mensajes SET leido_en = CURRENT_TIMESTAMP WHERE conversacion_id = :conversacion_id AND remitente_id <> :usuario_id AND leido_en IS NULL'
    )->execute(['conversacion_id' => $conversationId, 'usuario_id' => $userId]);
  }

  public function sendMessage(int $conversationId, int $userId, string $content): bool
  {
    $pdo = $this->database->getConnection();
    $pdo->beginTransaction();
    try {
      $conversation = $pdo->prepare(
        'SELECT id FROM conversaciones WHERE id = :id AND (comprador_id = :comprador_id OR vendedor_id = :vendedor_id) FOR UPDATE'
      );
      $conversation->execute([
        'id' => $conversationId,
        'comprador_id' => $userId,
        'vendedor_id' => $userId,
      ]);
      if ($conversation->fetchColumn() === false) {
        $pdo->rollBack();
        return false;
      }

      $pdo->prepare(
        'INSERT INTO mensajes (conversacion_id, remitente_id, contenido) VALUES (:conversacion_id, :remitente_id, :contenido)'
      )->execute([
        'conversacion_id' => $conversationId,
        'remitente_id' => $userId,
        'contenido' => $content,
      ]);
      $pdo->prepare('UPDATE conversaciones SET actualizado_en = CURRENT_TIMESTAMP WHERE id = :id')
        ->execute(['id' => $conversationId]);
      $pdo->commit();
      return true;
    } catch (Throwable $exception) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      throw $exception;
    }
  }

  public function messagesAfter(int $conversationId, int $afterId): array
  {
    $stmt = $this->database->getConnection()->prepare(
      'SELECT id, remitente_id, contenido, creado_en FROM mensajes WHERE conversacion_id = :conversacion_id AND id > :despues ORDER BY id ASC LIMIT 100'
    );
    $stmt->execute(['conversacion_id' => $conversationId, 'despues' => $afterId]);

    return $stmt->fetchAll();
  }
}
