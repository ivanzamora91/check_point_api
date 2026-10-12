<?php

use App\Servicios\Facial\AlineadorRostro;

it('recupera exactamente una similitud conocida (rotación, escala y traslación)', function () {
    $origen = [[10, 20], [50, 22], [30, 40], [15, 60], [45, 61]];
    [$a, $b, $tx, $ty] = [0.8 * cos(0.3), 0.8 * sin(0.3), 12.5, -4.0];

    $destino = array_map(fn ($p) => [$a * $p[0] - $b * $p[1] + $tx, $b * $p[0] + $a * $p[1] + $ty], $origen);

    $estimado = AlineadorRostro::estimarSimilitud($origen, $destino);

    expect($estimado[0])->toEqualWithDelta($a, 1e-9)
        ->and($estimado[1])->toEqualWithDelta($b, 1e-9)
        ->and($estimado[2])->toEqualWithDelta($tx, 1e-9)
        ->and($estimado[3])->toEqualWithDelta($ty, 1e-9);
});

it('produce la identidad cuando los puntos ya coinciden', function () {
    $puntos = [[38.29, 51.69], [73.53, 51.50], [56.02, 71.73], [41.54, 92.36], [70.72, 92.20]];

    expect(AlineadorRostro::estimarSimilitud($puntos, $puntos))
        ->sequence(
            fn ($a) => $a->toEqualWithDelta(1.0, 1e-9),
            fn ($b) => $b->toEqualWithDelta(0.0, 1e-9),
            fn ($tx) => $tx->toEqualWithDelta(0.0, 1e-9),
            fn ($ty) => $ty->toEqualWithDelta(0.0, 1e-9),
        );
});
