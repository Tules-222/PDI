<?php

declare(strict_types=1);

final class AuditRepository
{
  public function __construct(private Database $database)
  {
  }

  public function append(
    string $action,
    string $entity,
    ?int $entityId,
    string $detail,
    string $actor
  ): void {
    self::recordEvent(
      $this->database->getConnection(),
      $action,
      $entity,
      $entityId,
      $detail,
      $actor
    );
  }

  public static function recordEvent(
    PDO $pdo,
    string $action,
    string $entity,
    ?int $entityId,
    string $detail,
    string $actor
  ): void {
    $stmt = $pdo->prepare(
      'INSERT INTO admin_auditoria (accion, entidad, entidad_id, detalle, actor) VALUES (:accion, :entidad, :entidad_id, :detalle, :actor)'
    );
    $stmt->execute([
      'accion' => $action,
      'entidad' => $entity,
      'entidad_id' => $entityId,
      'detalle' => $detail,
      'actor' => $actor,
    ]);
  }
}
