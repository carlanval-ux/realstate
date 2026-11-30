<?php

declare(strict_types=1);

/*
 * Builds the two signing templates of the collaboration agreement FROM THE OWNER'S WORD DOCUMENT
 * (CLARTO_Acuerdo_colaboracion_inmobiliaria_v1.docx, identidad v2.0): same file, same design. It only
 *   - turns each [CAMPO] into a {{campo}} the panel fills (with the normal text style instead of the «pending field» one),
 *   - writes CLARTO SOLUTIONS, S.L. (config/clarto.php) where the document named Carlos as a self-employed person,
 *   - adapts the collaborator's paragraph and signature to persona física / jurídica (wording of the owner's Sagunt case),
 *   - adds DocuSeal's signature and date tags in the signature spaces (white, tiny: DocuSeal turns them into fields).
 * Annexes I and II stay as they are (blank forms).
 *
 *   php resources/firma/plantillas/generar.php <original.docx> <output dir>
 */
if ($argc < 3) {
    fwrite(STDERR, "uso: php generar.php <original.docx> <carpeta de salida>\n");
    exit(1);
}
[$source, $outDir] = [$argv[1], rtrim($argv[2], '/')];
const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

$versions = [
    'fisica' => [
        'cover' => '{{colaborador_nombre}}',
        'party' => ['{{colaborador_nombre}}', '{{colaborador_nif}}', '{{colaborador_domicilio}}',
            '{{#colaborador_registro_agentes}} y número de inscripción {{colaborador_registro_agentes}} en el registro de agentes inmobiliarios que corresponda{{/colaborador_registro_agentes}}'],
        'sign' => ['{{colaborador_nombre}}', 'NIF {{colaborador_nif}}', 'En su propio nombre'],
    ],
    'juridica' => [
        'cover' => '{{colaborador_razon_social}}',
        'party' => ['{{colaborador_razon_social}}', '{{colaborador_cif}}', '{{colaborador_domicilio}}',
            '{{#colaborador_registro_mercantil}}, inscrita en el Registro Mercantil {{colaborador_registro_mercantil}}{{/colaborador_registro_mercantil}}'
            .'{{#colaborador_registro_agentes}}, con número de inscripción {{colaborador_registro_agentes}} en el registro de agentes inmobiliarios que corresponda{{/colaborador_registro_agentes}}'
            .', y representada por {{representante_nombre}}, con NIF/NIE {{representante_nif}}, en su condición de {{representante_cargo}}'],
        'sign' => ['{{representante_nombre}}', 'NIF/NIE {{representante_nif}}', '{{representante_cargo}} de {{colaborador_razon_social}}'],
    ],
];

foreach ($versions as $suffix => $v) {
    $out = "{$outDir}/acuerdo-colaboracion-inmobiliaria-persona-{$suffix}.docx";
    copy($source, $out);
    $zip = new ZipArchive;
    $zip->open($out) === true || exit("no se puede abrir {$out}\n");
    $dom = new DOMDocument;
    $dom->preserveWhiteSpace = true;
    $dom->loadXML($zip->getFromName('word/document.xml'));
    $x = new DOMXPath($dom);
    $x->registerNamespace('w', W);

    $text = fn (DOMElement $p): string => implode('', array_map(fn ($t) => $t->textContent, iterator_to_array($x->query('.//w:t', $p))));
    $para = function (callable $match) use ($x, $text): DOMElement {
        foreach ($x->query('//w:body//w:p') as $p) {
            if ($match($text($p))) {
                return $p;
            }
        }
        throw new RuntimeException('párrafo no encontrado');
    };
    $runs = fn (DOMElement $p): array => iterator_to_array($x->query('./w:r', $p));
    $set = function (DOMElement $r, string $t) use ($x, $dom): void {
        foreach (iterator_to_array($x->query('./w:t', $r)) as $i => $node) {
            $i === 0 ? $node->nodeValue = '' : $r->removeChild($node);
        }
        $node = $x->query('./w:t', $r)->item(0) ?? $r->appendChild($dom->createElementNS(W, 'w:t'));
        $node->appendChild($dom->createTextNode($t));
        $node->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
    };
    $style = function (DOMElement $from, DOMElement $to) use ($x): void {   // the run takes $from's formatting
        $old = $x->query('./w:rPr', $to)->item(0);
        $new = $x->query('./w:rPr', $from)->item(0)?->cloneNode(true);
        if ($old) {
            $to->removeChild($old);
        }
        if ($new) {
            $to->insertBefore($new, $to->firstChild);
        }
    };
    $tagRun = function (string $tag) use ($dom): DOMElement {   // white 4 pt run: invisible on paper, read by DocuSeal
        $r = $dom->createElementNS(W, 'w:r');
        $rPr = $r->appendChild($dom->createElementNS(W, 'w:rPr'));
        $rPr->appendChild($dom->createElementNS(W, 'w:color'))->setAttributeNS(W, 'w:val', 'FFFFFF');
        $rPr->appendChild($dom->createElementNS(W, 'w:sz'))->setAttributeNS(W, 'w:val', '8');
        $rPr->appendChild($dom->createElementNS(W, 'w:szCs'))->setAttributeNS(W, 'w:val', '8');
        $t = $r->appendChild($dom->createElementNS(W, 'w:t'));
        $t->appendChild($dom->createTextNode($tag));

        return $r;
    };

    // Cover and «PARTES»
    $r = $runs($para(fn ($t) => $t === 'CLARTO  ·  [COLABORADOR]'));
    $set($r[0], 'CLARTO  ·  '.$v['cover']);
    $r = $runs($para(fn ($t) => str_starts_with($t, 'PARTES')));
    $set($r[1], '{{clarto_razon_social}} (CLARTO) y '.$v['cover']);

    // Place and date
    $r = $runs($para(fn ($t) => $t === '[LOCALIDAD], a [FECHA]'));
    $set($r[0], '{{localidad}}');
    $set($r[2], '{{fecha}}');
    $style($r[1], $r[0]);
    $style($r[1], $r[2]);

    // «Reunidos»: CLARTO SOLUTIONS, S.L. instead of the self-employed owner
    $clarto = $runs($para(fn ($t) => str_starts_with($t, 'De una parte, ')));
    $set($clarto[1], '{{clarto_razon_social}}');
    $set($clarto[3], '{{clarto_cif}}');
    $set($clarto[4], ', domicilio social en {{clarto_domicilio}}{{#clarto_registro_mercantil}}, inscrita en el Registro Mercantil {{clarto_registro_mercantil}}{{/clarto_registro_mercantil}}'
        .', y representada por {{clarto_representante}}, con NIF {{clarto_representante_nif}}, en su condición de {{clarto_representante_cargo}}');
    foreach ([5, 6, 7] as $i) {
        $set($clarto[$i], '');
    }

    // The collaborator
    $r = $runs($para(fn ($t) => str_starts_with($t, 'De otra parte, ')));
    [$name, $nif, $address, $rest] = $v['party'];
    $set($r[1], $name);
    $style($clarto[1], $r[1]);
    $set($r[3], $nif);
    $style($r[2], $r[3]);
    $set($r[5], $address);
    $style($r[4], $r[5]);
    $set($r[6], $rest);
    foreach ([7, 8, 9, 10] as $i) {
        $set($r[$i], '');
    }

    // 7.4 courts
    $r = $runs($para(fn ($t) => str_contains($t, 'Se someten a los Juzgados y Tribunales de [LOCALIDAD]')));
    foreach ($r as $i => $run) {
        if ($run->textContent === '[LOCALIDAD]') {
            $set($run, '{{localidad}}');
            $style($r[$i - 1], $run);
        }
    }

    // Contacts
    $clartoContact = $runs($para(fn ($t) => $t === 'Carlos Landaeta Valdivia · info@clarto.es · 960 30 31 31'))[0];
    $set($clartoContact, '{{clarto_representante}} · {{clarto_correo}} · {{clarto_telefono}}');
    $r = $runs($para(fn ($t) => $t === '[NOMBRE · CORREO · TELÉFONO]'))[0];
    $set($r, '{{contacto_nombre}} · {{contacto_correo}}{{#contacto_telefono}} · {{contacto_telefono}}{{/contacto_telefono}}');
    $style($clartoContact, $r);

    // Signatures: DocuSeal fields in the space above each line, «Fdo.» data, signing date
    foreach (['POR CLARTO' => 'CLARTO', 'POR EL COLABORADOR' => 'COLABORADOR'] as $heading => $role) {
        $line = $para(fn ($t) => $t === $heading)->nextSibling;
        while ($line !== null && $line->localName !== 'p') {
            $line = $line->nextSibling;
        }
        $line->parentNode->insertBefore($tagParagraph = $dom->createElementNS(W, 'w:p'), $line);
        $pPr = $tagParagraph->appendChild($dom->createElementNS(W, 'w:pPr'));
        $sp = $pPr->appendChild($dom->createElementNS(W, 'w:spacing'));
        $sp->setAttributeNS(W, 'w:before', '200');
        $sp->setAttributeNS(W, 'w:after', '0');
        $tagParagraph->appendChild($tagRun("{{Firma {$role};type=signature;role={$role};width=200;height=34}}"));
        $x->query('./w:pPr/w:spacing', $line)->item(0)?->setAttributeNS(W, 'w:before', '600');

        $fdo = $line->nextSibling;
        $date = $fdo->nextSibling->nextSibling;
        $who = $runs($fdo);
        $data = $runs($fdo->nextSibling);
        if ($role === 'CLARTO') {
            $set($who[1], '{{clarto_representante}}');
            $set($data[0], 'NIF {{clarto_representante_nif}} · {{clarto_representante_cargo}} de {{clarto_razon_social}}');
            [$boldName, $plain] = [$who[1], $data[0]];
        } else {
            $set($who[1], $v['sign'][0]);
            $style($boldName, $who[1]);
            $set($data[0], $v['sign'][1]);
            $set($data[2], $v['sign'][2]);
            $style($plain, $data[0]);
            $style($plain, $data[2]);
        }
        $d = $runs($date);
        $date->replaceChild($tagRun("{{Fecha{$role};type=datenow;role={$role};format=DD/MM/YYYY;width=90;height=14}}"), $d[1]);
    }

    $zip->addFromString('word/document.xml', $dom->saveXML());
    $zip->close();
    echo "{$out}\n";
}
