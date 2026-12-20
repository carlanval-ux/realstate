<?php

/* «Real estate intelligence», phase 2: duplicates across sources (#205) and summary of the offer history (#206). */
return [
    'columna' => 'Duplicate',
    'unido' => '= :registro (joined, :puntos points)',
    'posible' => '= :registro? (possible, :puntos points)',
    'separado' => '≠ :registro (not the same)',
    'revisar' => 'Duplicates',
    'ayuda' => 'The same property or sale can arrive in several ways (manual comparable, MVI, own inventory, imported stock, own closings). Once joined they count only once in valuations and indicators; nothing is deleted and you can undo the join at any time.',
    'guardar' => 'Save',
    'par' => 'Possible duplicate',
    'origenes' => ['automatico' => 'automatic join', 'manual' => 'decided by hand'],
    'decision' => 'Is it the same property?',
    'es_el_mismo' => 'It is the same',
    'no_es_el_mismo' => 'It is not the same',
    'motivo' => 'Reason (optional)',
    'unido_ok' => 'Joined: they count as a single property.',
    'separado_ok' => 'Separated: they count as different properties and will not be joined automatically again.',
    'recalcular' => 'Studies will take it into account the next time you calculate them.',
    'unir_distinto' => 'The data says they are not the same (:motivo). If they are anyway, write the reason.',
    'mismo_registro' => 'A comparable cannot be joined with itself.',
    'no_existe' => 'I cannot find :registro in your company\'s data.',
    'historico' => ':meses months · new :altas · withdrawn :retiradas · active today :activos',
];
