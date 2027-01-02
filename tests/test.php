<?php

declare(strict_types=1);

/**
 * Tests für Licht mit Dimmen und die Dimmgruppe, nachgebaut wie die Küche: Deckenlampe umgekehrt mit
 * Schaltaktor davor, Oberschränke mit hellem Start, Arbeitsplatte nur schaltbar, zwei Esstischlampen.
 *
 *   php -d disable_functions=time,microtime tests/test.php
 */

require __DIR__ . '/Symcon.php';
require __DIR__ . '/../Licht/module.php';
require __DIR__ . '/../Dimmgruppe/module.php';

function LICHT_Stimmung(int $id, string $grund): void
{
    Sym::$module[$id]->Stimmung($grund);
}

function LICHT_Dimmen(int $id, int $schritt): void
{
    Sym::$module[$id]->Dimmen($schritt);
}

function LICHT_HelligkeitSetzen(int $id, int $helligkeit): void
{
    Sym::$module[$id]->HelligkeitSetzen($helligkeit);
}

function LICHT_Hellste(int $id): int
{
    return Sym::$module[$id]->Hellste();
}

function LICHT_Vorbereiten(int $id): void
{
    Sym::$module[$id]->Vorbereiten();
}

$fehler = 0;
$anzahl = 0;

function gleich($ist, $soll, string $text): void
{
    global $fehler, $anzahl;
    $anzahl++;
    if ($ist !== $soll) {
        $fehler++;
        echo 'FEHLER  ' . $text . ': ist ' . json_encode($ist, JSON_UNESCAPED_UNICODE) . ', soll ' . json_encode($soll, JSON_UNESCAPED_UNICODE) . "\n";
    }
}

/** Eine Lampe mit Aktor: Der Status kommt eine halbe Sekunde nach dem Befehl. */
function lampe(string $name, bool $dimmbar, bool $getrennt = false): array
{
    $l = ['S' => Sym::knx($name, 0, 1, false), 'St' => Sym::knx($name . 'Status', 0, 1, false), 'D' => $dimmbar ? Sym::knx($name . 'Dimm', 0, 5, 0) : 0];
    $melde = fn (bool $an) => Sym::plane(Sym::$jetzt + 0.5, fn () => GetValue(Sym::wert($l['St'])) === $an ?: Sym::telegramm($l['St'], $an));
    Sym::$bus[$l['S']] = $melde;
    if ($dimmbar && !$getrennt) {
        Sym::$bus[$l['D']] = fn (int $wert) => $melde($wert > 0);
    }
    return $l;
}

function modul(string $klasse, array $eigenschaften): int
{
    $id = Sym::objekt('Instanz', 0, $klasse);
    $m = Sym::$module[$id] = new $klasse($id);
    $m->Create();
    $m->eigenschaften = $eigenschaften + $m->eigenschaften;
    return $id;
}

function aufbau(array $gruppe = [], int $startDecke = 100, int $startTisch = 100): array
{
    Sym::neu((float) strtotime('2026-12-29 18:00:00'));
    $k = ['Decke' => lampe('Decke', true, true), 'Ober' => lampe('Ober', true), 'Platte' => lampe('Platte', false), 'E1' => lampe('E1', true), 'E2' => lampe('E2', true)];
    foreach (['T1', 'T3', 'T4', 'TS', 'Kurz', 'M1', 'M2', 'Blau', 'SGruen', 'Rot1', 'Gruen1'] as $n) {
        $k[$n] = Sym::knx($n, 0, 1, false);
    }
    $k['Dimm'] = Sym::instanz('DPT3', 0, 'Dimm');
    Sym::variable(VARIABLETYPE_BOOLEAN, $k['Dimm'], 'Value0', 'Richtung', false);
    Sym::variable(VARIABLETYPE_INTEGER, $k['Dimm'], 'Value1', 'Schritt', 0);
    $k['G'] = modul('Dimmgruppe', []);
    $h = Sym::kind($k['G'], 'Helligkeit');
    $z = fn (string $n, array $mehr = []): array => ['SchaltenID' => $k[$n]['S'], 'StatusID' => Sym::wert($k[$n]['St']), 'DimmenID' => $k[$n]['D']] + $mehr;
    $taste = fn (string $n): string => json_encode([['Name' => $n, 'VariableID' => Sym::wert($k[$n])]]);
    $melder = json_encode([['VariableID' => Sym::wert($k['M1'])], ['VariableID' => Sym::wert($k['M2'])]]);
    $k['Kueche'] = modul('Licht', ['Lampen' => json_encode([
        $z('Decke', ['Dunkel' => 99, 'Hell' => 1, 'Start' => $startDecke, 'Getrennt' => true]),
        $z('Ober', ['Dunkel' => 45, 'Hell' => 100, 'Hellstart' => true, 'Stimmung' => true]), $z('Platte')
    ]), 'Tasten' => $taste('T1'), 'Melder' => $melder, 'HelligkeitID' => $h, 'LedsJung' => json_encode([['RotID' => $k['Rot1'], 'GruenID' => $k['Gruen1']]])]);
    $esstisch = fn (string $l, string $t): int => modul('Licht', ['Lampen' => json_encode([$z($l, ['Dunkel' => 40, 'Hell' => 100, 'Start' => $startTisch, 'Stimmung' => true])]), 'Tasten' => $taste($t), 'Melder' => $melder, 'HelligkeitID' => $h]);
    $k['Tisch1'] = $esstisch('E1', 'T3');
    $k['Tisch2'] = $esstisch('E2', 'T4');
    Sym::$module[$k['G']]->eigenschaften = $gruppe + [
        'Lichter' => json_encode(array_map(fn (string $n): array => ['InstanceID' => $k[$n]], ['Kueche', 'Tisch1', 'Tisch2'])),
        'WippenKurz' => json_encode([['Name' => 'Wippe', 'VariableID' => Sym::wert($k['Kurz']), 'Invertiert' => false]]),
        'WippenDimmen' => json_encode([['Name' => 'Halten', 'InstanceID' => $k['Dimm'], 'Invertiert' => false]]),
        'TastenStimmung' => $taste('TS'), 'LedsAn' => json_encode([['InstanceID' => $k['Blau']]]), 'LedsStimmung' => json_encode([['InstanceID' => $k['SGruen']]])
    ] + Sym::$module[$k['G']]->eigenschaften;
    foreach (['G', 'Kueche', 'Tisch1', 'Tisch2'] as $n) {
        Sym::$module[$k[$n]]->ApplyChanges();
    }
    Sym::telegramm($k['M1'], true);
    Sym::telegramm($k['M2'], true);
    Sym::weiter(10);
    return $k;
}

$druck = function (array $k, string $taste, bool $wert = true, float $warten = 5): array {
    $ab = count(Sym::$telegramme);
    Sym::telegramm($k[$taste], $wert);
    Sym::weiter($warten);
    return Sym::gesendet($ab);
};
$halten = function (array $k, bool $heller, int $mal): array {
    $ab = count(Sym::$telegramme);
    for ($i = 0; $i < $mal; $i++) {
        Sym::setze(Sym::kind($k['Dimm'], 'Value0'), $heller);
        Sym::setze(Sym::kind($k['Dimm'], 'Value1'), 5);
        Sym::weiter(0.5);
    }
    return Sym::gesendet($ab);
};
$wert = fn (array $k, string $was) => Sym::$module[$k['G']]->GetValue($was);
$an = fn (array $k): array => array_values(array_filter(['Decke', 'Ober', 'Platte', 'E1', 'E2'], fn (string $n): bool => GetValue(Sym::wert($k[$n]['St']))));

// --- Start: nichts wird geschaltet, nur die LEDs gesetzt
$k = aufbau();
gleich(array_values(array_filter(Sym::gesendet(), fn (string $t): bool => !str_starts_with($t, 'Rot1') && !str_starts_with($t, 'Gruen1'))), ['Blau=aus', 'SGruen=aus', 'DeckeDimm=1'], 'Start schaltet nichts, nur der getrennte Dimmer bekommt seinen Wert');
foreach (['G', 'Kueche', 'Tisch1', 'Tisch2'] as $n) {
    gleich(Sym::$module[$k[$n]]->status, IS_ACTIVE, 'Status ' . $n);
}
gleich($wert($k, 'Helligkeit'), 100, 'Helligkeit am Anfang');

// --- Taste 1: hell an, Deckenlampe umgekehrt und mit Schaltaktor
$t = $druck($k, 'T1');
gleich(array_slice($t, 0, 4), ['DeckeDimm=1', 'Decke=an', 'OberDimm=100', 'Platte=an'], 'Taste 1 an');
gleich($an($k), ['Decke', 'Ober', 'Platte'], 'Taste 1: Lampen');
gleich(in_array('Blau=an', $t, true), true, 'blaue LED an');

// --- Halten dunkler: nur Lampen, die an sind
$t = $halten($k, false, 1);
gleich($t, ['DeckeDimm=7', 'OberDimm=97'], 'ein Schritt dunkler');
$halten($k, false, 30);
gleich($wert($k, 'Helligkeit'), 1, 'unten bei 1 %');
gleich([GetValue(Sym::wert($k['Decke']['D'])), GetValue(Sym::wert($k['Ober']['D'])), GetValue(Sym::wert($k['E1']['D']))], [99, 45, 0], 'dunkelste Stufen, Esstisch bleibt aus');
gleich($halten($k, false, 1), [], 'am Ende keine Telegramme mehr');

// --- später eingeschaltete Lampe übernimmt die Helligkeit
$halten($k, true, 5);
gleich($wert($k, 'Helligkeit'), 31, 'heller');
gleich($druck($k, 'T3'), ['E1Dimm=58'], 'Esstisch 1 übernimmt 31 %');

// --- kurz: ein Schritt von 10 %, beide Richtungen
$t = $druck($k, 'Kurz', true);
gleich([$wert($k, 'Helligkeit'), $t], [41, ['DeckeDimm=59', 'OberDimm=67', 'E1Dimm=64']], 'kurz heller');
$druck($k, 'Kurz', false);
gleich($wert($k, 'Helligkeit'), 31, 'kurz dunkler');

// --- Schritt 0 ist Stopp
Sym::setze(Sym::kind($k['Dimm'], 'Value1'), 0);
Sym::weiter(1);
gleich($wert($k, 'Helligkeit'), 31, 'Stopp ändert nichts');

// --- eine Lampe bleibt an: Helligkeit bleibt; alle aus: Startwert, und kein Licht geht dadurch an
$druck($k, 'T1');
gleich([$an($k), $wert($k, 'Helligkeit')], [['E1'], 31], 'Küche aus, Esstisch bleibt');
$t = $druck($k, 'T3', true, 10);
gleich([$an($k), $wert($k, 'Helligkeit'), GetValue(Sym::wert($k['Decke']['D']))], [[], 100, 1], 'alle aus, Startwert');
gleich(in_array('E1Dimm=100', $t, true), false, 'Startwert schaltet den Esstisch nicht ein');
gleich($halten($k, false, 3), [], 'Dimmen ohne Licht macht nichts');
gleich($wert($k, 'Helligkeit'), 100, 'Dimmen ohne Licht ändert nichts');

// --- Stimmung aus dem Dunkeln, mit hellem Start der Oberschränke
$ab = count(Sym::$telegramme);
$druck($k, 'TS', true, 1);
gleich(GetValue(Sym::wert($k['Ober']['D'])), 100, 'Oberschränke starten hell');
Sym::weiter(5);
gleich([$an($k), GetValue(Sym::wert($k['Ober']['D'])), GetValue(Sym::wert($k['E1']['D'])), GetValue(Sym::wert($k['E2']['D']))], [['Ober', 'E1', 'E2'], 45, 40, 40], 'Stimmung aus dem Dunkeln');
gleich([$wert($k, 'Stimmung'), $wert($k, 'Helligkeit')], [true, 1], 'Stimmung aktiv');
gleich(in_array('SGruen=an', Sym::gesendet($ab), true), true, 'Stimmung LED grün');
gleich(Sym::$module[$k['Kueche']]->GetValue('Grund'), 'Stimmung: TS', 'Grund Küche');

// --- heller beendet die Stimmung
$t = $druck($k, 'Kurz', true);
gleich([$wert($k, 'Stimmung'), in_array('SGruen=aus', $t, true), $an($k)], [false, true, ['Ober', 'E1', 'E2']], 'heller beendet die Stimmung');

// --- Stimmung, wenn nur Decke und Arbeitsplatte an sind (alle übrigen aus): kein Zurücksetzen dazwischen
$k = aufbau();
Sym::telegramm($k['Decke']['St'], true);
Sym::telegramm($k['Platte']['St'], true);
Sym::weiter(10);
$druck($k, 'TS', true, 15);
gleich([$an($k), $wert($k, 'Helligkeit'), $wert($k, 'Stimmung')], [['Ober', 'E1', 'E2'], 1, true], 'Stimmung bei Decke an');

// --- Stimmung, wenn alles hell an ist
$k = aufbau();
$druck($k, 'T1');
$druck($k, 'T3');
$druck($k, 'T4');
$druck($k, 'TS', true, 15);
gleich([$an($k), GetValue(Sym::wert($k['Ober']['D'])), GetValue(Sym::wert($k['E2']['D'])), $wert($k, 'Stimmung')], [['Ober', 'E1', 'E2'], 45, 40, true], 'Stimmung aus hellem Licht');

// --- Melder: erst aus, wenn beide niemanden sehen, dann wieder hell; nie ein
Sym::telegramm($k['M1'], false);
Sym::weiter(10);
gleich(count($an($k)), 3, 'ein Melder genügt nicht');
Sym::telegramm($k['M2'], false);
Sym::weiter(10);
gleich([$an($k), $wert($k, 'Helligkeit'), $wert($k, 'Stimmung')], [[], 100, false], 'beide Melder ohne Präsenz');
Sym::telegramm($k['M1'], true);
Sym::weiter(10);
gleich($an($k), [], 'Melder schaltet nie ein');

// --- schnell aus und wieder an: Hellstart läuft nicht nach
$druck($k, 'TS', true, 1);
$druck($k, 'T1', true, 10);
gleich(in_array('Ober', $an($k), true), false, 'Aus während des hellen Starts bleibt aus');

// --- App: Regler
$k = aufbau();
$druck($k, 'T4');
Sym::$module[$k['G']]->RequestAction('Helligkeit', 50);
Sym::weiter(2);
gleich([$wert($k, 'Grund'), GetValue(Sym::wert($k['E2']['D']))], ['50 %: App', 70], 'Regler in der App');

// --- eigene Startwerte wie in der Küche: Decke 7 %, Esstisch 77 %
$k = aufbau([], 7, 77);
$dimm = fn (string $n): int => GetValue(Sym::wert($k[$n]['D']));
$t = $druck($k, 'T1');
gleich(array_slice($t, 0, 4), ['DeckeDimm=93', 'Decke=an', 'OberDimm=100', 'Platte=an'], 'Startwerte Küche');
gleich($wert($k, 'Helligkeit'), 100, 'Helligkeit ist die der hellsten Lampe');
gleich($druck($k, 'T3'), ['E1Dimm=86'], 'Startwert Esstisch, solange nicht gedimmt ist');
$druck($k, 'Kurz', true);
gleich([$dimm('Decke'), $dimm('Ober'), $dimm('E1')], [83, 100, 92], 'heller: jede von ihrer Helligkeit aus');
$druck($k, 'Kurz', false);
gleich([$dimm('Decke'), $dimm('Ober'), $dimm('E1'), $wert($k, 'Helligkeit')], [93, 94, 86, 90], 'dunkler: jede von ihrer Helligkeit aus');
gleich($druck($k, 'T4'), ['E2Dimm=94'], 'nach dem Dimmen übernimmt eine Lampe die hellste');
$halten($k, false, 20);
gleich([$dimm('Decke'), $dimm('Ober'), $dimm('E1'), $dimm('E2')], [99, 45, 40, 40], 'unten alle gleich');
gleich($wert($k, 'Stimmung'), false, 'mit Decke keine Stimmung');
$druck($k, 'Kurz', true);
gleich([$dimm('Decke'), $dimm('Ober'), $dimm('E1')], [89, 51, 46], 'danach gemeinsam heller');
Sym::$module[$k['G']]->RequestAction('Helligkeit', 50);
Sym::weiter(2);
gleich([$dimm('Decke'), $dimm('Ober'), $dimm('E1')], [50, 72, 70], 'Regler stellt alle gleich');
$druck($k, 'T1');
$druck($k, 'T3');
$druck($k, 'T4', true, 10);
gleich([$an($k), $wert($k, 'Gedimmt'), $dimm('Decke')], [[], false, 93], 'alle aus: Startwerte, Decke vorbereitet');
$druck($k, 'T4');
gleich([$dimm('E2'), $wert($k, 'Helligkeit')], [86, 77], 'nur Esstisch 2: Startwert');
Sym::$module[$k['G']]->RequestAction('Helligkeit', 77);
gleich($druck($k, 'T1', true, 6), ['DeckeDimm=24', 'Decke=an', 'OberDimm=100', 'Platte=an', 'Rot1=aus', 'Gruen1=an', 'OberDimm=87'], 'nach dem Regler übernimmt die Küche dessen Wert');
Sym::$module[$k['Kueche']]->puffer = [];
gleich(Sym::$module[$k['Kueche']]->Hellste(), 77, 'nach einem Neustart aus dem letzten Dimmwert');

// --- Stimmung aus dem Startzustand, danach hell
$k = aufbau([], 7, 77);
$druck($k, 'T1');
$druck($k, 'TS', true, 15);
gleich([$an($k), $wert($k, 'Stimmung'), $dimm('Ober'), $dimm('E1')], [['Ober', 'E1', 'E2'], true, 45, 40], 'Stimmung aus Startwerten');

// --- Stimmung aus einem Skript
Sym::$module[$k['G']]->RequestAction('Stimmung', true);
Sym::weiter(6);
gleich([$an($k), $wert($k, 'Stimmung')], [['Ober', 'E1', 'E2'], true], 'Stimmung aus einem Skript');

// --- Invertierte Wippe
$k = aufbau(['WippenKurz' => '[]']);
$druck($k, 'T4');
$halten($k, false, 2);
Sym::$module[$k['G']]->eigenschaften['WippenDimmen'] = json_encode([['Name' => 'Halten', 'InstanceID' => $k['Dimm'], 'Invertiert' => true]]);
Sym::$module[$k['G']]->ApplyChanges();
$halten($k, false, 1);
gleich($wert($k, 'Helligkeit'), 94, 'invertiert');

// --- Licht ohne Dimmen wie bisher (alte Listen ohne die neuen Spalten)
Sym::neu((float) strtotime('2026-12-29 18:00:00'));
$l = lampe('Alt', false);
$taste = Sym::knx('T', 0, 1, false);
$id = modul('Licht', ['Lampen' => json_encode([['SchaltenID' => $l['S'], 'StatusID' => Sym::wert($l['St'])]]), 'Tasten' => json_encode([['Name' => 'T', 'VariableID' => Sym::wert($taste)]])]);
Sym::$module[$id]->ApplyChanges();
Sym::telegramm($taste, true);
Sym::weiter(6);
Sym::telegramm($taste, false);
Sym::weiter(6);
gleich([Sym::$module[$id]->status, Sym::gesendet()], [IS_ACTIVE, ['Alt=an', 'Alt=aus']], 'Licht ohne Dimmen unverändert');
Sym::telegramm($l['St'], true);
Sym::weiter(1);
gleich(Sym::$module[$id]->GetValue('Grund'), 'An: von Extern', 'von Extern unverändert');

// --- falsche IDs
$k = aufbau(['WippenDimmen' => json_encode([['Name' => 'x', 'InstanceID' => 999, 'Invertiert' => false]])]);
gleich(Sym::$module[$k['G']]->status, 201, 'falsche ID gibt Fehler');

// --- Anstoß von außen nach dem Start: sofort prüfen, ohne selbst zu lesen, einmal je Start
$k = aufbau();
$druck($k, 'T1');
$gelesen = 0;
foreach ([$k['M1'], $k['M2'], $k['Decke']['St'], $k['Ober']['St'], $k['Platte']['St']] as $id) {
    Sym::$lesbar[$id] = function () use (&$gelesen): void { $gelesen++; };
}
$m = Sym::$module[$k['Kueche']];
$m->MessageSink(0, 0, IPS_KERNELMESSAGE, [KR_READY]);
foreach (['M1', 'M2'] as $n) {
    SetValue(Sym::wert($k[$n]), false);
}
Sym::$post = [];
Sym::weiter(290);
gleich(count($an($k)), 3, 'nach dem Start fünf Minuten auf den Anstoß warten');
$m->RequestAction('Startzustand', 0);
Sym::weiter(2);
gleich([$an($k), $m->GetValue('Grund'), $gelesen], [[], 'Aus: keine Präsenz beim Start', 0], 'Anstoß: schaltet aus, ohne zu lesen');
$ab = count(Sym::$telegramme);
$m->RequestAction('Startzustand', 0);
Sym::weiter(400);
gleich([Sym::gesendet($ab), $gelesen], [[], 0], 'der Anstoß wirkt nur einmal, der eigene Start entfällt');
$m->MessageSink(0, 0, IPS_KERNELMESSAGE, [KR_READY]);
Sym::weiter(370);
gleich($gelesen, 5, 'ohne Anstoß liest das Modul nach 5 bis 6 Minuten selbst');
$g = Sym::$module[$k['G']];
$g->MessageSink(0, 0, IPS_KERNELMESSAGE, [KR_READY]);
$ab = count(Sym::$telegramme);
$g->RequestAction('Startzustand', 0);
$g->RequestAction('Startzustand', 0);
Sym::verarbeite();
gleich(Sym::gesendet($ab), ['Blau=aus', 'SGruen=aus'], 'Dimmgruppe: Anstoß setzt die LEDs einmal');

echo $anzahl . ' Prüfungen, ' . $fehler . " Fehler\n";
exit($fehler > 0 ? 1 : 0);
