<?php
// Bestätigungsmail an Interessenten nach der Online-Bewertung.
// Nur romanbecker.de. Die Schwesterseiten nutzen dieselbe submit.php, bekommen
// aber bewusst keine Bestätigungsmail (Vorgabe Roman Becker, 28.12.2026).

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/vornamen.php';

/** Darf für diese Anfrage eine Bestätigung raus? */
function bestaetigung_erlaubt($type, $site, $origin, $email, $name) {
    if ($type !== 'immobilienbewertung' || $site !== 'roman') return false;
    if (!in_array($origin, ['https://romanbecker.de', 'https://www.romanbecker.de'], true)) return false;
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return false;
    if (preg_match('/@example\.(com|org|net)$/i', $email)) return false;
    // Das Formular darf nicht als Versender fremder Werbung taugen.
    if (mb_strlen($name) > 80 || preg_match('~https?:|www\.|[<>\r\n]~i', $name)) return false;
    return true;
}

/** Höchstens drei Bestätigungen je Adresse in 24 Stunden. Die laufende Anfrage steht schon im Log. */
function bestaetigung_limit_erreicht($logPfad, $email) {
    if (!is_readable($logPfad)) return false;
    $seit = time() - 24 * 3600;
    $n = 0;
    foreach (file($logPfad, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $zeile) {
        $e = json_decode($zeile, true);
        if (!is_array($e) || ($e['type'] ?? '') !== 'immobilienbewertung') continue;
        if (strcasecmp($e['email'] ?? '', $email) === 0 && strtotime($e['zeit'] ?? '') >= $seit) $n++;
    }
    return $n > 3;
}

/** "wagner" und "WAGNER" werden zu "Wagner", gemischte Schreibweisen bleiben unverändert. */
function name_ordnen($s) {
    $s = trim(preg_replace('/\s+/u', ' ', $s));
    if ($s === '' || preg_match('/\s/u', $s)) return $s;
    if ($s === mb_strtolower($s) || (mb_strlen($s) > 2 && $s === mb_strtoupper($s))) {
        return mb_convert_case($s, MB_CASE_TITLE, 'UTF-8');
    }
    return $s;
}

/** Anrede aus dem Vornamen. Ist er nicht eindeutig, bleibt es beim vollen Namen. */
function anrede_zeile($vorname, $nachname) {
    $vorname = name_ordnen($vorname);
    $nachname = name_ordnen($nachname);
    $neutral = 'Guten Tag ' . trim($vorname . ' ' . $nachname) . ',';
    if ($vorname === '' || $nachname === '') return $neutral;
    if (preg_match('~[&+/,]|\bund\b|\bu\.~iu', $vorname . ' ' . $nachname)) return $neutral;

    $rest = $vorname;
    $titel = '';
    $fest = '';
    if (preg_match('/^(herr|frau)\s+(.+)$/iu', $rest, $m)) {
        $fest = mb_strtolower($m[1]) === 'herr' ? 'm' : 'w';
        $rest = $m[2];
    }
    if (preg_match('/^dr\.?\s+(.+)$/iu', $rest, $m)) {
        $titel = 'Dr. ';
        $rest = $m[1];
    }
    $erster = mb_strtolower(preg_split('/[\s\-]+/u', $rest)[0]);
    $g = $fest ?: vorname_geschlecht($erster);
    if ($g === 'm') return 'Guten Tag Herr ' . $titel . $nachname . ',';
    if ($g === 'w') return 'Guten Tag Frau ' . $titel . $nachname . ',';
    return $neutral;
}

/**
 * Baut Betreff, HTML und Text. $d enthält unmaskierte Werte.
 * Ohne Preisspanne hat der Rechner keinen Wert gezeigt (Lage außerhalb des Gebiets).
 */
function bestaetigung_bauen(array $d) {
    $w = function ($k) use ($d) { return trim((string)($d[$k] ?? '')); };
    $h = function ($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); };
    $mitWert = $w('ergebnis') !== '' && $w('preisspanne') !== '';

    $betreff = 'Ihre Online-Bewertung';
    $ortTeile = array_filter([$w('strasse'), $w('ort')]);
    if ($ortTeile) $betreff .= ': ' . implode(', ', $ortTeile);

    $adresse = implode(', ', array_filter([$w('strasse'), trim($w('plz') . ' ' . $w('ort'))]));
    $angaben = [];
    $angaben[] = implode(', ', array_filter([$w('objektart'), $adresse]));
    // Nur Felder, die der Rechner für diese Objektart abfragt: Wer die Objektart
    // wechselt, schickt verdeckte Eingaben aus dem ersten Versuch mit.
    $art = $w('objektart');
    if ($art !== 'Grundstück' && $w('wohnflaeche')) $angaben[] = 'Wohnfläche: ' . $w('wohnflaeche') . ' m²';
    if (($art === 'Haus' || $art === 'Grundstück') && $w('grundstueck')) $angaben[] = 'Grundstück: ' . $w('grundstueck') . ' m²';
    if ($art !== 'Grundstück' && $w('baujahr')) $angaben[] = 'Baujahr: ' . $w('baujahr');
    if ($art === 'Mehrfamilienhaus') {
        $euro = function ($v) { return ctype_digit($v) ? number_format((int)$v, 0, ',', '.') : $v; };
        if ($w('miete_monat'))    $angaben[] = 'Kaltmiete: ' . $euro($w('miete_monat')) . ' € im Monat';
        elseif ($w('miete_jahr')) $angaben[] = 'Kaltmiete: ' . $euro($w('miete_jahr')) . ' € im Jahr';
    }
    $angaben = array_values(array_filter($angaben));

    $spanne = str_replace(' – ', ' bis ', $w('preisspanne'));
    $einleitung = $mitWert
        ? 'vielen Dank für Ihre Anfrage auf romanbecker.de. Hier ist das Ergebnis Ihrer Online-Bewertung:'
        : 'vielen Dank für Ihre Anfrage auf romanbecker.de. Für diese Lage kann der Online-Rechner keinen Wert berechnen. Er deckt Köln, den Rhein-Erft-Kreis, Leverkusen und Bergisch Gladbach ab.';
    $danach = $mitWert ? [
        'Der Wert ist eine erste Orientierung. Die genaue Lage, der Zustand und die Ausstattung können den Preis nach oben oder unten verändern. Das lässt sich online nur grob erfassen. Besondere Lagen, zum Beispiel am Rautenstrauchkanal in Lindenthal oder in einem Kranhaus im Rheinauhafen, sind im Ergebnis nicht erfasst. Das gilt auch für besondere Ausstattung wie einen Pool.',
        'Genauer wird es bei einer Besichtigung. Ich sehe mir Ihre Immobilie gerne an und erstelle Ihnen eine Immobilien-Wertanalyse. Das ist für Sie kostenlos und unverbindlich.',
        'Ich rufe Sie zeitnah an. Sie erreichen mich auch direkt unter 0177 515 69 69 oder mit einer Antwort auf diese E-Mail.',
        'Stimmt eine Angabe nicht? Dann antworten Sie mir kurz, und ich rechne neu.',
    ] : [
        'Ihre Angaben sind bei mir angekommen. Ich rufe Sie zeitnah an. Sie erreichen mich auch direkt unter 0177 515 69 69 oder mit einer Antwort auf diese E-Mail.',
    ];
    $abbinder = [
        'Immobilienmakler (IHK)',
        '',
        'Roman Becker Immobilien',
        'Datenschwester GmbH',
        'Weißhausstraße 23, 50939 Köln',
        '',
        'Telefon: 0177 515 69 69',
        'E-Mail: rb@datenschwester.de',
        'Web: romanbecker.de',
        '',
        'Geschäftsführer: Roman Becker',
        'Amtsgericht Köln, HRB 90736',
    ];
    $hinweis = 'Sie erhalten diese E-Mail, weil mit Ihrer Adresse auf romanbecker.de eine Online-Bewertung angefordert wurde.';

    // Textfassung
    $t = [$d['anrede'], '', $einleitung, ''];
    if ($mitWert) array_push($t, 'Geschätzter Wert: ' . $w('ergebnis'), 'Orientierungsspanne: ' . $spanne, '');
    if ($angaben) { $t[] = 'Ihre Angaben:'; foreach ($angaben as $a) $t[] = $a; $t[] = ''; }
    foreach ($danach as $a) { $t[] = $a; $t[] = ''; }
    array_push($t, 'Herzliche Grüße', 'Roman Becker', '');
    foreach ($abbinder as $a) $t[] = $a;
    array_push($t, '', $hinweis);
    $text = implode("\n", $t) . "\n";

    // HTML-Fassung
    $p = '<p style="margin:0 0 16px;">';
    $s = $p . $h($d['anrede']) . '</p>' . $p . $h($einleitung) . '</p>';
    if ($mitWert) {
        $s .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 20px;"><tr><td style="background:#f6f3ee;border-left:4px solid #c2a68c;padding:16px 20px;">'
            . '<span style="font-size:14px;color:#555555;">Geschätzter Wert</span><br>'
            . '<strong style="font-size:26px;line-height:36px;color:#0a3626;">' . $h($w('ergebnis')) . '</strong><br>'
            . '<span style="font-size:14px;color:#555555;">Orientierungsspanne: ' . $h($spanne) . '</span></td></tr></table>';
    }
    if ($angaben) $s .= $p . '<strong>Ihre Angaben:</strong><br>' . implode('<br>', array_map($h, $angaben)) . '</p>';
    foreach ($danach as $a) {
        $s .= $p . str_replace('0177 515 69 69', '<a href="tel:+491775156969" style="color:#0a3626;white-space:nowrap;">0177 515 69 69</a>', $h($a)) . '</p>';
    }
    $s .= '<p style="margin:0 0 20px;">Herzliche Grüße<br><strong>Roman Becker</strong></p>';
    $ab = [];
    foreach ($abbinder as $a) {
        $z = $h($a);
        $z = str_replace('0177 515 69 69', '<a href="tel:+491775156969" style="color:#0a3626;">0177 515 69 69</a>', $z);
        $z = str_replace('rb@datenschwester.de', '<a href="mailto:rb@datenschwester.de" style="color:#0a3626;">rb@datenschwester.de</a>', $z);
        $z = str_replace('Web: romanbecker.de', 'Web: <a href="https://romanbecker.de/" style="color:#0a3626;">romanbecker.de</a>', $z);
        if ($a === 'Roman Becker Immobilien') $z = '<strong>' . $z . '</strong>';
        $ab[] = $z;
    }
    $s .= '<div style="border-top:1px solid #dddddd;padding-top:16px;font-size:14px;line-height:21px;color:#444444;">' . implode('<br>', $ab) . '</div>'
        . '<p style="margin:16px 0 0;font-size:12px;line-height:18px;color:#777777;">' . $h($hinweis) . '</p>';
    $html = '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $h($betreff) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#ffffff;"><div style="max-width:600px;margin:0 auto;padding:24px 20px;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:24px;color:#222222;">'
        . $s . '</div></body></html>';

    return ['betreff' => $betreff, 'html' => $html, 'text' => $text];
}
