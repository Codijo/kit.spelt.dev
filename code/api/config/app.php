<?php

/*
 * Só as chaves que o produto muda: o resto vem do config/app.php do framework, que o Laravel
 * funde com este arquivo (array_merge raso).
 *
 * O `timezone` continua UTC de propósito: é o fuso em que o Eloquent grava e lê toda data do
 * banco. Trocá-lo deslocaria em 3 h cada linha já gravada.
 */
return [
    // Em que fuso o `dailyAt`/`weeklyOn` do routes/console.php é lido. Sem esta chave o agendador
    // usa UTC, e um expurgo marcado para 03:20 rodava 00:20 em Brasília, fora da janela de
    // madrugada (achado na Fábrica de Lead, 2026-11-09).
    'schedule_timezone' => env('SCHEDULE_TIMEZONE', 'America/Sao_Paulo'),
];
