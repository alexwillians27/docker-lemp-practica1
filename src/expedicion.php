<?php
/**
 * =====================================================================
 *  expedicion.php · Forja de Héroes II · La party y la mazmorra
 * =====================================================================
 *  0613 DWES · UD3 · Tarea de refuerzo (sin nota)
 *  Autor/a: Alejandro Mancheño González
 */

declare(strict_types=1);

require_once __DIR__ . '/inc/reglas.php';
require_once __DIR__ . '/inc/datos-' . VARIANTE . '.php';

// =====================================================================
// R2 · LA PARTY
// =====================================================================
/* Recorremos cada miembro del grupo para calcular sus estadísticas base,
   su estado actual y construir su barra de vida visual. */
foreach ($party as $i => $heroe) {
    $nivel   = intdiv($heroe['xp'], XP_POR_NIVEL) + 1;
    $vidaMax = VIDA_BASE + $heroe['constitucion'] * MULT_VIDA[$heroe['clase']];
    $pctVida = ($heroe['vida'] / $vidaMax) * 100;

    // Cálculo de daño con match sobre la clase (sin default, como pide R3)
    $danio = match ($heroe['clase']) {
        'Guerrera'  => ($heroe['fuerza'] ** 2) / 10 + $nivel * 2,
        'Hechicero' => $heroe['inteligencia'] * 3 + ($nivel ** 2) / 4,
        'Pícara'    => $heroe['destreza'] * 2 + $nivel ** 1.5,
        'Clérigo'   => ($heroe['inteligencia'] + $heroe['constitucion']) * 1.5 + $nivel,
    };

    // Estado según el porcentaje de vida restante
    if ($heroe['vida'] <= 0) {
        $estado = 'K.O.';
    } elseif ($pctVida < 35) {
        $estado = 'En peligro';
    } elseif ($pctVida < 70) {
        $estado = 'Herido';
    } else {
        $estado = 'En pie';
    }

    // Posición táctica en el combate con switch
    switch ($heroe['clase']) {
        case 'Guerrera':
        case 'Clérigo':
            $posicion = 'Primera línea';
            break;
        case 'Pícara':
            $posicion = 'Flanco';
            break;
        case 'Hechicero':
            $posicion = 'Retaguardia';
            break;
        default:
            $posicion = 'Reserva';
            break;
    }

    $poder = (int) round($danio * $nivel);

    // Barra de vida construida carácter a carácter con un bucle for
    $bloquesLlenos = (int) round(($pctVida / 100) * BLOQUES_BARRA);
    $barra = '';
    for ($b = 1; $b <= BLOQUES_BARRA; $b++) {
        if ($b <= $bloquesLlenos) {
            $barra .= '█';
        } else {
            $barra .= '░';
        }
    }

    // Guardamos los valores calculados dentro de la matriz $party
    $party[$i]['nivel']    = $nivel;
    $party[$i]['vidaMax']  = $vidaMax;
    $party[$i]['pctVida']  = $pctVida;
    $party[$i]['danio']    = $danio;
    $party[$i]['poder']    = $poder;
    $party[$i]['estado']   = $estado;
    $party[$i]['posicion'] = $posicion;
    $party[$i]['barra']    = $barra;
}

# Totales globales del grupo usando array_sum y array_column
$vidaParty    = array_sum(array_column($party, 'vida'));
$vidaMaxParty = array_sum(array_column($party, 'vidaMax'));
$poderParty   = array_sum(array_column($party, 'poder'));
$nivelMedio   = array_sum(array_column($party, 'nivel')) / count($party);

// Segundo recorrido para calcular daño activo, héroes en pie y elegir al líder
$danioParty    = 0;
$heroesActivos = 0;
$lider         = null;
$poderLider    = -1;

foreach ($party as $heroe) {
    if ($heroe['estado'] === 'K.O.') {
        continue;
    }
    $danioParty += $heroe['danio'];
    $heroesActivos++;

    if ($heroe['poder'] > $poderLider) {
        $lider      = $heroe['nombre'];
        $poderLider = $heroe['poder'];
    }
}

// Comprobamos si hay Pícara o Clérigo en el equipo para eventos de sala
$clasesParty = array_column($party, 'clase');
$hayPicara   = in_array('Pícara', $clasesParty, true);
$hayClerigo  = in_array('Clérigo', $clasesParty, true);

// =====================================================================
// R4 · LA EXPEDICIÓN (sala a sala)
// =====================================================================
$oro             = $oroInicial;
$xpGanada        = 0;
$diario          = [];
$salasExploradas = 0;

/* Recorremos las salas de la mazmorra una por una aplicando el efecto
   correspondiente según su tipo y deteniendo el avance si la party cae. */
foreach ($salas as $n => $sala) {
    $salasExploradas++;
    $numSala = $n + 1;
    $nombre  = $sala['nombre'];
    $valor   = $sala['valor'];

    switch ($sala['tipo']) {
        case 'vacía':
            $diario[] = "Sala $numSala: $nombre (vacía)";
            continue 2; // Salta directamente a la siguiente iteración del foreach

        case 'trampa':
            if ($hayPicara) {
                $diario[] = "Sala $numSala: $nombre (trampa evitada por la Pícara)";
            } else {
                $vidaParty -= $valor;
                $diario[] = "Sala $numSala: $nombre (trampa, -$valor de vida)";
            }
            break;

        case 'combate':
            $danioRecibido = intdiv($valor, 4);
            $vidaParty    -= $danioRecibido;
            $xpGanada     += $valor;
            $diario[] = "Sala $numSala: $nombre (combate, -$danioRecibido de vida, +$valor XP)";
            break;

        case 'tesoro':
            $oro += $valor;
            $textoDiario = "Sala $numSala. $nombre: +$valor mo";

            if (isset($sala['objeto'])) {
                $objeto = $sala['objeto'];
                $inventario[$objeto] = ($inventario[$objeto] ?? 0) + 1;
                $textoDiario .= " y «" . $objeto . "»";
            }

            $diario[] = $textoDiario . ".";
            break;

        case 'descanso':
            $curacion   = $hayClerigo ? $valor * 2 : $valor;
            $vidaParty += $curacion;

            if ($vidaParty > $vidaMaxParty) {
                $vidaParty = $vidaMaxParty;
            }

            $notaClerigo = $hayClerigo ? " (bendición del Clérigo)" : "";
            $diario[] = "Sala $numSala. $nombre: descanso, +$curacion de vida$notaClerigo.";
            break;
    }

    // Si tras la sala la party se queda sin vida, cortamos la expedición
    if ($vidaParty <= 0) {
        $vidaParty = 0;
        $diario[]  = "La party ha caído y no puede continuar.";
        break;
    }
}

$salasPendientes = count($salas) - $salasExploradas;

// =====================================================================
// R5 · EL JEFE
// =====================================================================
$tieneLlave = array_key_exists($jefe['llave'], $inventario);
$golpe      = (int) round($danioParty);
$vidaJefe   = $jefe['vida'];
$rondas     = [];

if ($vidaParty <= 0) {
    $resultado = 'Derrota';
    $motivo    = 'la party cayó antes de alcanzar al jefe.';
} elseif (!$tieneLlave) {
    $resultado = 'Puerta sellada';
    $motivo    = 'falta «' . $jefe['llave'] . '» en el inventario.';
} else {
    # Combate por turnos contra el jefe hasta que alguno caiga o lleguemos al límite
    $ronda = 0;
    while ($vidaJefe > 0 && $vidaParty > 0 && $ronda < MAX_RONDAS) {
        $ronda++;
        $vidaJefe = max(0, $vidaJefe - $golpe);

        if ($vidaJefe > 0) {
            $vidaParty = max(0, $vidaParty - $jefe['ataque']);
        }

        $rondas[] = [
            'ronda'     => $ronda,
            'vidaJefe'  => $vidaJefe,
            'vidaParty' => $vidaParty,
        ];
    }

    $resultado = match (true) {
        $vidaJefe <= 0  => 'Victoria',
        $vidaParty <= 0 => 'Derrota',
        default         => 'Retirada',
    };

    $motivo = match ($resultado) {
        'Victoria' => "derrotado en $ronda rondas (+{$jefe['recompensa']} mo).",
        'Derrota'  => "la party cayó en la ronda $ronda.",
        'Retirada' => 'se alcanzó el límite de ' . MAX_RONDAS . ' rondas.',
    };

    if ($resultado === 'Victoria') {
        $oro += $jefe['recompensa'];
    }
}

// =====================================================================
// R4 (cont.) · INVENTARIO FINAL
// =====================================================================
$valorInventario = 0;
foreach ($inventario as $objeto => $cantidad) {
    $valorInventario += $cantidad * ($precios[$objeto] ?? 0);
}

$totalObjetos = array_sum($inventario);

// Ordenamos una copia de mayor a menor cantidad manteniendo los nombres como clave
$inventarioOrdenado = $inventario;
arsort($inventarioOrdenado);
$objetoMasAbundante = array_key_first($inventarioOrdenado) ?? 'Ninguno';

// =====================================================================
// R6 · EL MAPA
// =====================================================================
// Recorremos filas y columnas con for anidados para contar cada tipo de celda
$conteoCeldas = [];
for ($fila = 0; $fila < count($mapa); $fila++) {
    for ($col = 0; $col < count($mapa[$fila]); $col++) {
        $celda = $mapa[$fila][$col];
        $conteoCeldas[$celda] = ($conteoCeldas[$celda] ?? 0) + 1;
    }
}

$mapaCoherente = ($conteoCeldas['S'] ?? 0) === count($salas);

// Barra de vida final de la party completa
$pctVidaParty = $vidaMaxParty > 0 ? ($vidaParty / $vidaMaxParty) * 100 : 0;
$bloquesParty = (int) round(($pctVidaParty / 100) * BLOQUES_BARRA);
$barraParty   = '';
for ($b = 1; $b <= BLOQUES_BARRA; $b++) {
    $barraParty .= ($b <= $bloquesParty) ? '█' : '░';
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Expedición · <?= htmlspecialchars($nombreMazmorra) ?> · Forja de Héroes II</title>
    <link rel="stylesheet" href="css/estilo.css">
</head>
<body>
<main>
    <span class="insignia">VARIANTE <?= htmlspecialchars(VARIANTE) ?></span>
    <h1><?= htmlspecialchars($nombreMazmorra) ?></h1>
    <p class="subtitulo">Informe de expedición · líder: <?= htmlspecialchars($lider ?? 'Ninguno') ?></p>

    <h2>La party</h2>
    <table>
        <tr><th>Héroe</th><th>Clase</th><th>Nivel</th><th>Vida</th><th>Daño</th><th>Poder</th><th>Posición</th><th>Estado</th></tr>
        <?php foreach ($party as $heroe): ?>
            <tr>
                <td><?= htmlspecialchars($heroe['nombre']) ?></td>
                <td><?= htmlspecialchars($heroe['clase']) ?></td>
                <td><?= $heroe['nivel'] ?></td>
                <td><span class="barra mini"><?= $heroe['barra'] ?></span> <?= $heroe['vida'] ?>/<?= $heroe['vidaMax'] ?></td>
                <td><?= number_format($heroe['danio'], 1, ',', '.') ?></td>
                <td><?= $heroe['poder'] ?></td>
                <td><?= htmlspecialchars($heroe['posicion']) ?></td>
                <?php if ($heroe['estado'] === 'K.O.' || $heroe['estado'] === 'En peligro'): ?>
                    <td class="peligro"><?= htmlspecialchars($heroe['estado']) ?></td>
                <?php else: ?>
                    <td class="vida"><?= htmlspecialchars($heroe['estado']) ?></td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
    </table>

    <div class="rejilla">
        <div class="stat"><div class="etq">Poder total</div><div class="val"><?= $poderParty ?></div></div>
        <div class="stat"><div class="etq">Nivel medio</div><div class="val"><?= number_format($nivelMedio, 1, ',', '.') ?></div></div>
        <div class="stat"><div class="etq">Daño por ronda</div><div class="val"><?= number_format($danioParty, 1, ',', '.') ?></div></div>
        <div class="stat"><div class="etq">Héroes activos</div><div class="val"><?= $heroesActivos ?> / <?= count($party) ?></div></div>
    </div>

    <h2>Diario de la expedición</h2>
    <ol class="diario">
        <?php foreach ($diario as $linea): ?>
            <li><?= htmlspecialchars($linea) ?></li>
        <?php endforeach; ?>
    </ol>
    <p>Salas exploradas: <?= $salasExploradas ?> de <?= count($salas) ?>
        <?php if ($salasPendientes > 0): ?>
            <span class="peligro">(<?= $salasPendientes ?> sin explorar)</span>
        <?php endif; ?>
        · XP ganada: <?= $xpGanada ?></p>

    <h2>El jefe: <?= htmlspecialchars($jefe['nombre']) ?></h2>
    <p>Vida <?= $jefe['vida'] ?> · ataque <?= $jefe['ataque'] ?> · golpe de la party: <?= $golpe ?> por ronda</p>
    <?php if (!empty($rondas)): ?>
        <table>
            <tr><th>Ronda</th><th>Vida del jefe</th><th>Vida de la party</th></tr>
            <?php foreach ($rondas as $r): ?>
                <tr>
                    <td><?= $r['ronda'] ?></td>
                    <td><?= $r['vidaJefe'] ?></td>
                    <td><?= $r['vidaParty'] ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
    <?php endif; ?>
    <p class="resultado <?= $resultado === 'Victoria' ? 'vida' : 'peligro' ?>">
        <strong><?= htmlspecialchars($resultado) ?></strong> · <?= htmlspecialchars($motivo) ?>
    </p>
    <p class="barra vida">PARTY <?= $barraParty ?> <?= $vidaParty ?>/<?= $vidaMaxParty ?></p>

    <h2>Inventario</h2>
    <table>
        <tr><th>Objeto</th><th>Cantidad</th><th>Precio</th><th>Subtotal</th></tr>
        <?php foreach ($inventarioOrdenado as $objeto => $cantidad): ?>
            <?php $precio = $precios[$objeto] ?? 0; ?>
            <tr>
                <td><?= htmlspecialchars($objeto) ?></td>
                <td><?= $cantidad ?></td>
                <td><?= $precio ?> mo</td>
                <td><?= $cantidad * $precio ?> mo</td>
            </tr>
        <?php endforeach; ?>
    </table>
    <div class="rejilla">
        <div class="stat"><div class="etq">Objetos</div><div class="val"><?= $totalObjetos ?></div></div>
        <div class="stat"><div class="etq">Valor del inventario</div><div class="val"><?= $valorInventario ?> mo</div></div>
        <div class="stat"><div class="etq">Oro final</div><div class="val"><?= $oro ?> mo</div></div>
        <div class="stat"><div class="etq">Más abundante</div><div class="val peq"><?= htmlspecialchars($objetoMasAbundante) ?></div></div>
    </div>

    <h2>Mapa de la mazmorra</h2>
    <table class="mapa">
        <?php foreach ($mapa as $fila): ?>
            <tr>
                <?php foreach ($fila as $celda): ?>
                    <td class="<?= htmlspecialchars(LEYENDA_MAPA[$celda][0] ?? '') ?>"><?= htmlspecialchars($celda) ?></td>
                <?php endforeach; ?>
            </tr>
        <?php endforeach; ?>
    </table>
    <p>
        <?php foreach ($conteoCeldas as $caracter => $total): ?>
            <?= htmlspecialchars($caracter) ?> (<?= htmlspecialchars(LEYENDA_MAPA[$caracter][1] ?? 'Desconocido') ?>): <?= $total ?> ·
        <?php endforeach; ?>
    </p>
    <?php if ($mapaCoherente): ?>
        <p class="vida">✔ Mapa coherente con las salas de la expedición.</p>
    <?php else: ?>
        <p class="peligro">✘ El número de salas en el mapa no coincide con la expedición.</p>
    <?php endif; ?>

    <footer>Informe generado el <?= date('d/m/Y H:i') ?> con PHP <?= PHP_VERSION ?> · cada recarga lo recalcula todo desde cero.</footer>
</main>
</body>
</html>