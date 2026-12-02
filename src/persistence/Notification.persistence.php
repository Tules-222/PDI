<?php

declare(strict_types=1);

final class NotificationRepository
{
  public function __construct(private Database $database)
  {
  }

  public function notificationsForUser(int $userId): array
  {
    $stmt = $this->database->getConnection()->prepare(
      'SELECT id, tipo, mensaje, enlace, leida_en, creado_en FROM notificaciones WHERE usuario_id = :usuario_id ORDER BY id DESC LIMIT 100'
    );
    $stmt->execute(['usuario_id' => $userId]);

    return $stmt->fetchAll();
  }

  public function unreadMessagesForUser(int $userId): array
  {
    $stmt = $this->database->getConnection()->prepare(
      'SELECT m.id, m.contenido, m.creado_en, c.id AS conversacion_id, CASE WHEN c.comprador_id = :comprador_id THEN v.nombre ELSE b.nombre END AS interlocutor FROM mensajes m INNER JOIN conversaciones c ON c.id = m.conversacion_id INNER JOIN usuarios b ON b.id = c.comprador_id INNER JOIN usuarios v ON v.id = c.vendedor_id WHERE (c.comprador_id = :comprador_filtro OR c.vendedor_id = :vendedor_filtro) AND m.remitente_id <> :remitente_id AND m.leido_en IS NULL ORDER BY m.id DESC LIMIT 100'
    );
    $stmt->execute([
      'comprador_id' => $userId,
      'comprador_filtro' => $userId,
      'vendedor_filtro' => $userId,
      'remitente_id' => $userId,
    ]);

    return $stmt->fetchAll();
  }

  public function markAllRead(int $userId): void
  {
    $this->database->getConnection()->prepare(
      'UPDATE notificaciones SET leida_en = CURRENT_TIMESTAMP WHERE usuario_id = :usuario_id AND leida_en IS NULL'
    )->execute(['usuario_id' => $userId]);
  }

  public function pendingCountForUser(int $userId): int
  {
    $query = $this->database->getConnection()->prepare(
      'SELECT (SELECT COUNT(*) FROM notificaciones WHERE usuario_id = :usuario_notificaciones AND leida_en IS NULL) + (SELECT COUNT(*) FROM mensajes m INNER JOIN conversaciones c ON c.id = m.conversacion_id WHERE (c.comprador_id = :usuario_comprador OR c.vendedor_id = :usuario_vendedor) AND m.remitente_id <> :usuario_remitente AND m.leido_en IS NULL)'
    );
    $query->execute([
      'usuario_notificaciones' => $userId,
      'usuario_comprador' => $userId,
      'usuario_vendedor' => $userId,
      'usuario_remitente' => $userId,
    ]);

    return (int) $query->fetchColumn();
  }
}
