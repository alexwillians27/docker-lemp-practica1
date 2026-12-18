<?php
declare(strict_types=1);

/**
 * Operaciones del mercado que tocan varias tablas a la vez:
 * compras (transacción), estadísticas e importación/exportación CSV.
 */
final class MercadoModelo
{
    /** Pasos ejecutados en la última compra, para enseñarlos en pantalla. */
    public array $traza = [];

    public function __construct(private PDO $pdo) {}

    /**
     * Un aventurero compra $cantidad unidades de un objeto.
     *
     * Son CUATRO escrituras que tienen que ocurrir todas o ninguna:
     *   1. restar el oro al aventurero
     *   2. restar el stock al objeto
     *   3. meter el objeto en su zurrón
     *   4. registrar la compra
     *
     * @param bool $conTransaccion false = versión SIN transacción (para ver el problema)
     * @param bool $forzarFallo    true  = simula un fallo justo después de cobrar el oro
     * @throws DomainException si no hay oro o stock suficiente
     * @throws PDOException     si falla la base de datos
     */
    public function comprar(int $aventureroId, int $objetoId, int $cantidad, bool $conTransaccion = true, bool $forzarFallo = false): void
    {
        $this->traza = [];
        if ($cantidad < 1) {
            throw new DomainException('La cantidad debe ser al menos 1.');
        }

        try {
            // a) Transacción
            if ($conTransaccion) {
                $this->pdo->beginTransaction();
                $this->traza[] = 'BEGIN: empieza la transacción.';
            } else {
                $this->traza[] = 'Sin transacción: cada escritura se guarda por separado.';
            }

            // b) Leer oro y precio/stock (bloqueando filas si hay transacción)
            $bloqueo = $conTransaccion ? ' FOR UPDATE' : '';
            $stmt = $this->pdo->prepare('SELECT oro FROM aventureros WHERE id = ?' . $bloqueo);
            $stmt->execute([$aventureroId]);
            $aventurero = $stmt->fetch();
            if ($aventurero === false) {
                throw new DomainException('El aventurero no existe.');
            }

            $stmt = $this->pdo->prepare('SELECT precio, stock FROM objetos WHERE id = ?' . $bloqueo);
            $stmt->execute([$objetoId]);
            $objeto = $stmt->fetch();
            if ($objeto === false) {
                throw new DomainException('El objeto no existe.');
            }
            $this->traza[] = "Leído: oro {$aventurero['oro']}, precio {$objeto['precio']}, stock {$objeto['stock']}.";

            // c) Comprobar stock y oro
            $total = (int) $objeto['precio'] * $cantidad;
            if ((int) $objeto['stock'] < $cantidad) {
                throw new DomainException("Stock insuficiente: quedan {$objeto['stock']} y se piden $cantidad.");
            }
            if ((int) $aventurero['oro'] < $total) {
                throw new DomainException("Oro insuficiente: cuesta $total y solo tiene {$aventurero['oro']}.");
            }

            // d) Restar oro
            $stmt = $this->pdo->prepare('UPDATE aventureros SET oro = oro - :total WHERE id = :id');
            $stmt->execute([':total' => $total, ':id' => $aventureroId]);
            $this->traza[] = "Cobrados $total de oro al aventurero.";

            // e) Fallo simulado
            if ($forzarFallo) {
                throw new RuntimeException('Fallo simulado tras cobrar');
            }

            // f) Restar stock
            $stmt = $this->pdo->prepare('UPDATE objetos SET stock = stock - :cantidad WHERE id = :id');
            $stmt->execute([':cantidad' => $cantidad, ':id' => $objetoId]);
            $this->traza[] = "Restadas $cantidad unidades al stock del objeto.";

            // g) Zurrón: insertar o sumar cantidad si ya lo tenía
            $stmt = $this->pdo->prepare(
                'INSERT INTO zurron (aventurero_id, objeto_id, cantidad)
                 VALUES (:a, :o, :c) AS nuevo
                 ON DUPLICATE KEY UPDATE cantidad = zurron.cantidad + nuevo.cantidad'
            );
            $stmt->execute([':a' => $aventureroId, ':o' => $objetoId, ':c' => $cantidad]);
            $this->traza[] = 'Objeto añadido al zurón del aventurero.';

            // h) Registrar la compra
            $stmt = $this->pdo->prepare(
                'INSERT INTO compras (aventurero_id, objeto_id, cantidad, precio_unitario)
                 VALUES (:a, :o, :c, :p)'
            );
            $stmt->execute([
                ':a' => $aventureroId,
                ':o' => $objetoId,
                ':c' => $cantidad,
                ':p' => $objeto['precio'],
            ]);
            $this->traza[] = 'Compra registrada en el histórico.';

            // i) Confirmar
            if ($conTransaccion) {
                $this->pdo->commit();
                $this->traza[] = 'COMMIT: todos los cambios guardados.';
            }
        } catch (Throwable $ex) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
                $this->traza[] = 'ROLLBACK: se deshacen todos los cambios.';
            }
            throw $ex;
        }
    }

    /** Oro gastado por cada aventurero (LEFT JOIN para incluir a quien no ha comprado). */
    public function oroGastadoPorAventurero(): array
    {
        return $this->pdo->query(
            'SELECT a.nombre, COALESCE(SUM(c.cantidad * c.precio_unitario), 0) AS gastado
               FROM aventureros a
          LEFT JOIN compras c ON c.aventurero_id = a.id
              WHERE a.usuario <> \'admin\'
           GROUP BY a.id, a.nombre
           ORDER BY gastado DESC'
        )->fetchAll();
    }

    public function ultimasCompras(int $limite = 10): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT c.id, c.fecha, a.nombre AS aventurero, o.nombre AS objeto,
                    c.cantidad, c.precio_unitario, c.cantidad * c.precio_unitario AS total
               FROM compras c
               JOIN aventureros a ON a.id = c.aventurero_id
               JOIN objetos o     ON o.id = c.objeto_id
           ORDER BY c.fecha DESC, c.id DESC
              LIMIT :limite'
        );
        // LIMIT necesita un entero: con bindValue + PARAM_INT funciona tenga o no
        // activada la emulación de sentencias preparadas
        $stmt->bindValue(':limite', $limite, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * Importa (o actualiza) objetos desde un CSV separado por ';'
     * Cabecera esperada: nombre;tipo;rareza;precio;stock;descripcion
     *
     * Todo el fichero va en UNA transacción: si una línea es incorrecta,
     * no se importa ninguna.
     *
     * @return array{insertados:int, actualizados:int, errores:list<string>}
     */
    public function importarCsv(string $ruta): array
    {
        $resultado = ['insertados' => 0, 'actualizados' => 0, 'errores' => []];
        $esperada  = ['nombre', 'tipo', 'rareza', 'precio', 'stock', 'descripcion'];

        // TODO 7.1 · Abre el fichero con fopen() en modo lectura.
        $f = fopen($ruta, 'r');
        if ($f === false) {
            throw new RuntimeException('No se ha podido abrir el fichero CSV.');
        }

        try {
            // TODO 7.2 · Lee la cabecera, quita el BOM y comprueba que es la esperada.
            $cabecera = fgetcsv($f, null, ';', '"', '');
            if ($cabecera === false) {
                throw new DomainException('El fichero CSV está vacío.');
            }
            $cabecera[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) ($cabecera[0] ?? ''));
            if ($cabecera !== $esperada) {
                throw new DomainException(
                    'Cabecera incorrecta. Se esperaba: ' . implode(';', $esperada) . '.'
                );
            }

            // TODO 7.3 · Prepara UNA vez el INSERT ... AS n ON DUPLICATE KEY UPDATE ...
            $stmt = $this->pdo->prepare(
                'INSERT INTO objetos (nombre, tipo, rareza, precio, stock, descripcion)
                 VALUES (:nombre, :tipo, :rareza, :precio, :stock, :descripcion) AS n
                 ON DUPLICATE KEY UPDATE
                    tipo = n.tipo, rareza = n.rareza, precio = n.precio,
                    stock = n.stock, descripcion = n.descripcion'
            );

            // TODO 7.4 · Transacción y recorrido de las líneas
            $this->pdo->beginTransaction();
            $linea = 1;
            while (($campos = fgetcsv($f, null, ';', '"', '')) !== false) {
                $linea++;
                if ($campos === [null]) {
                    continue;
                }
                if (count($campos) !== count($esperada)) {
                    $resultado['errores'][] = "Línea $linea: debe tener " . count($esperada) . ' columnas.';
                    continue;
                }
                [$d, $errores] = ObjetoModelo::validar(array_combine($esperada, $campos));
                if ($errores) {
                    $resultado['errores'][] = "Línea $linea: " . implode(' ', $errores);
                    continue;
                }
                $stmt->execute([
                    ':nombre'      => $d['nombre'],
                    ':tipo'        => $d['tipo'],
                    ':rareza'      => $d['rareza'],
                    ':precio'      => $d['precio'],
                    ':stock'       => $d['stock'],
                    ':descripcion' => $d['descripcion'] === '' ? null : $d['descripcion'],
                ]);
                if ($stmt->rowCount() === 1) {
                    $resultado['insertados']++;
                } else {
                    $resultado['actualizados']++;
                }
            }

            // TODO 7.5 · Cerrar; rollback si hay errores, commit si todo está bien.
            fclose($f);
            if ($resultado['errores']) {
                $this->pdo->rollBack();
                $resultado['insertados'] = 0;
                $resultado['actualizados'] = 0;
            } else {
                $this->pdo->commit();
            }
        } catch (Throwable $ex) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if (is_resource($f)) {
                fclose($f);
            }
            throw $ex;
        }

        return $resultado;
    }
}
