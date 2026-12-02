<?php

declare(strict_types=1);

final class OwnedContentRepository
{
  public function __construct(private Database $database)
  {
  }

  public function storesForUser(int $userId): array
  {
    $stmt = $this->database->getConnection()->prepare(
      'SELECT e.id, e.nombre, e.descripcion, e.rubro, e.localidad, e.provincia, e.estado, e.logo_path, e.banner_path, e.color_primario, e.color_secundario, COUNT(p.id) AS productos FROM emprendimientos e LEFT JOIN productos p ON p.emprendimiento_id = e.id WHERE e.usuario_id = :usuario_id GROUP BY e.id ORDER BY e.id ASC'
    );
    $stmt->execute(['usuario_id' => $userId]);

    return $stmt->fetchAll();
  }

  public function productsForUser(int $userId): array
  {
    $stmt = $this->database->getConnection()->prepare(
      'SELECT p.id, p.nombre, p.precio, p.descripcion, p.categoria, p.condicion, p.unidad, p.cantidad_minima, p.stock, p.estado, p.motivo_revision, p.oferta_precio, p.oferta_inicio, p.oferta_fin, p.oferta_estado, p.oferta_motivo_revision, e.nombre AS emprendimiento_nombre, e.estado AS emprendimiento_estado FROM productos p LEFT JOIN emprendimientos e ON e.id = p.emprendimiento_id WHERE p.usuario_id = :usuario_id ORDER BY p.id DESC'
    );
    $stmt->execute(['usuario_id' => $userId]);

    return $stmt->fetchAll();
  }
}
