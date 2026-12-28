<?php
/**
 * Govee - Abrufdienst
 *
 * Bewusst OHNE Shebang-Zeile. Aufgerufen wird die Datei ausschliesslich als
 * Argument von php (aus dienst.sh und aus postinstall.sh); die CLI-Fassung
 * von PHP entfernt eine Shebang-Zeile zwar selbst, jeder andere Aufrufweg
 * gibt sie aber als Text aus - beim Selbsttest stand sie so als erste Zeile
 * vor dem Ergebnis.
 *
 * Aufgaben:
 *   1. Den Antwortport 4002 halten. Das ist der Kern: die Govee-Leuchten
 *      schicken ihre Antwort IMMER an Port 4002 des Anfragenden. Nur ein
 *      Prozess kann diesen Port haben. Deshalb fragt der Dienst ab, und
 *      Oberflaeche wie Miniserver-Endpunkt reichen ihre Wuensche ueber eine
 *      Warteschlange an ihn weiter, statt selbst zu funken.
 *   2. Im eingestellten Takt devStatus abfragen und das Abbild schreiben.
 *   3. Die Werte ueber das MQTT-Gateway veroeffentlichen.
 *   4. Die Warteschlange abarbeiten.
 *
 * Aufruf:
 *   php govee_dienst.php               Dienst starten (macht dienst.sh)
 *   php govee_dienst.php --selbsttest  Nachbau gegen die Sollwerte messen
 *   php govee_dienst.php --einmal      einen Durchlauf, dann beenden
 *   php govee_dienst.php --mqtt-leeren zurueckbehaltene MQTT-Themen abraeumen
 *                                      (aus uninstall/uninstall)
 *
 * Protokolliert wird ausschliesslich in die Datei. Das Startskript leitet
 * stdout ohnehin dorthin um - ein zweiter Kanal schriebe jede Zeile doppelt.
 *
 * Kompatibel mit PHP 7.4 und PHP 8.x.
 */

error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);

/* Bibliothek finden. Installiert oder Archiv entscheidet der eigene
 * Ablageort: installiert liegt diese Datei unter <home>/bin/plugins/<ordner>,
 * im ausgepackten Archiv unter <archiv>/bin. Bis 0.9.20 wurden drei
 * Kandidaten der Reihe nach probiert, und der erste lautete aus einem Archiv
 * unter / /webfrontend/html/plugins/bin/gv_lib.php ab der Laufwerkswurzel -
 * was dort lag, lief als Bibliothek, auch wenn die eigene daneben lag (in WSL
 * gemessen, Pruefung-Govee-0.9.21, Fall C4). Bauart ZendureSolarFlow 0.9.26. */
$gv_lib = null;
if (basename(dirname(__DIR__)) === 'plugins') {
    $gv_kandidaten = array(dirname(dirname(dirname(__DIR__))) . '/webfrontend/html/plugins/'
        . basename(__DIR__) . '/gv_lib.php');
} else {
    $gv_kandidaten = array(dirname(__DIR__) . '/webfrontend/html/gv_lib.php');
}
foreach ($gv_kandidaten as $gv_kandidat) {
    if (is_file($gv_kandidat)) {
        $gv_lib = $gv_kandidat;
        break;
    }
}
if ($gv_lib === null) {
    fwrite(STDERR, "gv_lib.php nicht gefunden - Plugin neu installieren.\n");
    exit(2);
}
require_once $gv_lib;

/* ---------------- Selbsttest ----------------
 * Ohne Geraet, ohne Netz: rechnet die ptReal-Bauteile durch und vergleicht
 * sie mit den Sollwerten aus dem Forumsbeitrag. Ein Nachbau, der nur
 * "laeuft", ist nicht geprueft. */
if (in_array('--selbsttest', $argv, true)) {
    list($anzahl, $fehl, $text) = gv_selbsttest();
    echo $text, "\n";
    exit($fehl > 0 ? 1 : 0);
}

/* Nur bekannte Schalter. Ohne diese Wache startete JEDER unbekannte
 * Schalter den Dienst - `--hilfe` tat es am 05.09.2026 an der Anlage, ohne
 * ein Wort auszugeben. Ein Werkzeug, das auf eine Frage mit einem
 * Dauerlauf antwortet, ist eine Falle. */
/* Befehle, die die Statusabfrage NICHT sichtbar macht - siehe die Messung
 * in gv_befehl_lan(). */
define('GV_STILLE_BEFEHLE', array('szene', 'segment', 'musik', 'balken', 'pt'));

$gv_bekannt = array('--selbsttest', '--einmal', '--mqtt-leeren');
foreach (array_slice($argv, 1) as $gv_arg) {
    if (!in_array($gv_arg, $gv_bekannt, true)) {
        fwrite(STDERR, "Unbekannter Schalter: " . $gv_arg . "
"
             . "Aufruf: " . basename($argv[0]) . " [--selbsttest | --einmal | --mqtt-leeren]
"
             . "  ohne Schalter laeuft der Dienst dauerhaft;
"
             . "  gestartet und angehalten wird er ueber bin/dienst.sh.
");
        exit(2);
    }
}

/* Ohne Wurzel, oder aus einem ausgepackten Archiv heraus: nichts anlegen,
 * nichts abfragen, keinen Port binden (gv_keine_wurzel_abbruch() in
 * gv_lib.php). Bis 0.9.20 lief ein Archiv unter einer echten Wurzel hier als
 * Dienst bzw. Einmallauf der Anlage - mit deren Konfiguration, Warteschlange
 * und Protokoll (in WSL gemessen, Pruefung-Govee-0.9.21, Faelle B6/B7). Der
 * Selbsttest oben ist ausgenommen: er prueft nur den Nachbau. */
gv_keine_wurzel_abbruch('govee_dienst.php');

/* Aus der Deinstallation (M5): die zurueckbehaltenen Themen dieser Linie
 * abraeumen und enden - ohne Sperre, ohne Port, ohne Protokoll. */
if (in_array('--mqtt-leeren', $argv, true)) {
    foreach (gv_mqtt_abraeumen() as $gv_zeile) {
        echo $gv_zeile, "\n";
    }
    exit(0);
}

$gv_einmal = in_array('--einmal', $argv, true);
$gv_p = gv_paths();
/* PHP-Fehler des laufenden Dienstes gehoeren ins Protokoll (B48, 17.09.2026).
 *
 * dienst.sh startet mit 'nohup php ... >> <datei> 2>&1'; den Deskriptor haelt
 * die SCHALE. Loescht log_maint.pl die Datei (RAM-Scheibe, Regeln/06), zeigen
 * stdout und stderr auf einen geloeschten Inode. PHP-CLI am Geraet schreibt
 * Laufzeitfehler mit display_errors = stderr, log_errors = 1 und leerem
 * error_log genau dorthin - Warnungen und Absturzgruende gingen verloren.
 * Am Geraet gemessen an BatterieBMS (17.09.2026: fd 1/2 '(deleted)'), die
 * Abhilfe dort im Wegwerfbaum in beide Richtungen geeicht (Regeln/03, 'Die
 * dritte Protokollart'). error_log auf die Protokolldatei oeffnet sie je
 * Meldung neu und legt sie an, wenn sie fehlt - wie gv_log(). Die
 * Kommandozeilenzweige darueber bleiben bei stdout. */
ini_set('log_errors', '1');
ini_set('display_errors', '0');
ini_set('error_log', $gv_p['log']);

/* Seit 0.9.30 (Gruppe 3 / MQTT, E1): die Warteschlange liegt unter warteschlange/ - befehle/ gehoert der
 * Befehlsbruecke (zustand.json, waechter.json, mosquitto/), und dieser Dienst loescht jede *.json seiner
 * Warteschlange. */
@mkdir(gv_warteschlange_ordner(), 0775, true);
@mkdir($gv_p['datadir'] . '/antworten', 0775, true);

/* Nur EIN Dienst. Ohne diese Sperre banden zwei Dienste denselben
 * UDP-Port 4002 (am Geraet mit `ss -lunp` gesehen: zwei Sockel); die
 * Antworten der Leuchten verteilen sich dann auf beide, und jeder haelt
 * die Haelfte fuer Ausfall. Das Handle muss leben, solange der Dienst
 * lebt - deshalb steht es in einer Variablen und wird nicht geschlossen.
 * Der Einmallauf nimmt die Sperre auch: er fragt dieselben Geraete. */
$gv_sperre = @fopen($gv_p['datadir'] . '/dienst.sperre', 'c');
if ($gv_sperre === false) {
    fwrite(STDERR, "Sperrdatei nicht anzulegen: " . $gv_p['datadir'] . "/dienst.sperre
");
    exit(3);
}
if (!flock($gv_sperre, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Es laeuft bereits ein Govee-Dienst. Zweiter Start abgebrochen.
");
    exit(3);
}

gv_log('Dienst gestartet (PID ' . getmypid() . ', PHP ' . PHP_VERSION . ').');

/* Sauber beenden, wenn das Startskript SIGTERM schickt. pcntl ist nicht auf
 * jedem System geladen - ohne die Erweiterung endet der Dienst durch das
 * Signal selbst, nur ohne Abschiedszeile im Protokoll. */
$gv_laeuft = true;
if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, function () {
        global $gv_laeuft;
        $gv_laeuft = false;
    });
    pcntl_signal(SIGINT, function () {
        global $gv_laeuft;
        $gv_laeuft = false;
    });
}

/* ---------------- Antwortport ----------------
 * Einmal oeffnen und halten. Vor einem zweiten Dienst schuetzt die Sperre
 * oben, nicht der Port: UDP 4002 laesst sich ein zweites Mal binden (C3,
 * govee_agenten/code Befund 3). Gelingt das Oeffnen nicht, wird beendet
 * statt danebengefunkt. */
list($gv_horcher, $gv_meldung) = gv_antwortport_oeffnen();
if ($gv_horcher === null) {
    gv_log('ABBRUCH: ' . $gv_meldung);
    gv_zustand_schreiben($gv_meldung);
    exit(1);
}
gv_log('Antwortport ' . GV_PORT_ANTWORT . ' geoeffnet.');
gv_alte_befehle_verwerfen();
gv_alte_warteschlange_raeumen();

/**
 * Das Lebenszeichen - und die letzte Stoerung.
 *
 * Ein leerer $fehler loescht die bisherige NICHT. Bis 0.9.8 tat er das, und
 * weil der Waechter den Dienst binnen einer Minute neu startet, war die
 * Ursache eines Absturzes verschwunden, bevor jemand hinsah. Quittiert wird
 * sie in der Oberflaeche.
 */
function gv_zustand_schreiben($fehler = '', $runde = false)
{
    $alt = gv_zustand();
    $neu = array(
        'ts'  => time(),
        'pid' => getmypid(),
    );
    /* Rundenzaehler 0..999 (seit 0.9.30, Entwurf gv 2.2, E3): je LAN-Runde eins weiter, umlaufend; gv_zaehler()
     * liest ihn fuer HTTP (ZAEHLER) und MQTT (status/zaehler). Ohne Runde bleibt er stehen. */
    $z = (isset($alt['zaehler']) && is_numeric($alt['zaehler'])) ? (int) $alt['zaehler'] : -1;
    if ($runde) {
        $neu['zaehler'] = $z < 0 ? 0 : ($z + 1) % 1000;
    } elseif ($z >= 0) {
        $neu['zaehler'] = $z;
    }
    if ((string) $fehler !== '') {
        $neu['fehler'] = (string) $fehler;
        $neu['fehler_ts'] = time();
    } else {
        $neu['fehler'] = isset($alt['fehler']) ? (string) $alt['fehler'] : '';
        $neu['fehler_ts'] = isset($alt['fehler_ts']) ? (int) $alt['fehler_ts'] : 0;
    }
    gv_abbild_datei('zustand', $neu);
}

/**
 * Eine Runde Statusabfrage ueber ALLE LAN-Geraete.
 *
 * Erst alle Fragen hinausschicken, dann einmal horchen - so dauert eine Runde
 * nicht (Anzahl x Wartezeit), sondern nur eine Wartezeit. Die Antworten
 * werden ueber die Absender-IP zugeordnet.
 */
function gv_runde($horcher, $geraete, $wartezeit = 2)
{
    $frage = gv_msg('devStatus', new stdClass());
    $offen = array();
    foreach ($geraete as $nr => $g) {
        if ($g['art'] !== 'lan') {
            continue;
        }
        /* Ein Name wird je Runde aufgeloest; zugeordnet wird ueber die IP,
         * von der die Leuchte antwortet (C6). Bis 0.9.22 stand hier der Name
         * als Schluessel, und eine so eingetragene Leuchte galt dauerhaft als
         * nicht erreichbar (govee_agenten/code, Befund 6). */
        $ziel = gv_adresse_aufloesen($g['ip']);
        if ($ziel === '') {
            gv_log_gebremst('name_' . $nr, 'Geraet ' . $nr . ' (' . $g['name'] . '): der Name '
                . $g['ip'] . ' ist nicht aufloesbar.');
            continue;
        }
        list($ok, $fehler) = gv_udp_senden($ziel, GV_PORT_BEFEHL, $frage);
        if (!$ok) {
            gv_log_gebremst('send_' . $nr, 'Geraet ' . $nr . ' (' . $g['name'] . '): ' . $fehler);
            continue;
        }
        $offen[$ziel] = $nr;
    }
    $treffer = array();
    if ($offen) {
        foreach (gv_udp_horchen($horcher, $wartezeit, 60, $offen) as $a) {
            if (!isset($offen[$a['von']])) {
                continue;
            }
            $m = isset($a['json']['msg']) && is_array($a['json']['msg']) ? $a['json']['msg'] : array();
            if (!isset($m['cmd']) || $m['cmd'] !== 'devStatus') {
                continue;
            }
            $d = isset($m['data']) && is_array($m['data']) ? $m['data'] : array();
            $farbe = isset($d['color']) && is_array($d['color']) ? $d['color'] : array();
            $treffer[$offen[$a['von']]] = array(
                /* Die Rohantwort, gekappt. Welche Felder eine bestimmte
                 * Leuchte ueberhaupt liefert, beantwortet nur sie selbst -
                 * die Zuordnung darunter verengt sie auf sechs bekannte. */
                'roh'    => substr((string) json_encode($d), 0, 600),
                'an'     => isset($d['onOff']) ? (int) $d['onOff'] : null,
                'hell'   => isset($d['brightness']) ? (int) $d['brightness'] : null,
                'kelvin' => isset($d['colorTemInKelvin']) ? (int) $d['colorTemInKelvin'] : null,
                'r'      => isset($farbe['r']) ? (int) $farbe['r'] : null,
                'g'      => isset($farbe['g']) ? (int) $farbe['g'] : null,
                'b'      => isset($farbe['b']) ? (int) $farbe['b'] : null,
            );
        }
    }
    return $treffer;
}

/**
 * Eine Runde ueber die CLOUD-Geraete.
 *
 * Bis 0.9.8 gab es sie nicht: gv_cloud_zustand() war definiert und wurde
 * nirgends aufgerufen. Ein als Cloud eingerichtetes Geraet liess sich
 * schalten, meldete am Endpunkt aber dauerhaft OK=0 und Striche.
 *
 * Sie laeuft im Cloud-Takt, nicht im LAN-Takt: die Schnittstelle hat eine
 * Anfragegrenze von 30 Abfragen je Minute und Geraet.
 */
function gv_runde_cloud($geraete)
{
    $treffer = array();
    foreach ($geraete as $nr => $g) {
        if ($g['art'] !== 'cloud') {
            continue;
        }
        list($antwort, $meldung) = gv_cloud_zustand($g['sku'], $g['device']);
        if ($antwort === null) {
            gv_log_gebremst('cloudzustand_' . $nr, 'Cloud-Zustand ' . $g['name'] . ': ' . $meldung);
            continue;
        }
        /* Die Antwort traegt eine Liste von Faehigkeiten. Gelesen wird, was
         * da ist - was fehlt, bleibt null und wird nicht erfunden. */
        $werte = array('an' => null, 'hell' => null, 'kelvin' => null,
                       'r' => null, 'g' => null, 'b' => null);
        $caps = isset($antwort['payload']['capabilities'])
            ? (array) $antwort['payload']['capabilities'] : array();
        foreach ($caps as $c) {
            $instanz = isset($c['instance']) ? (string) $c['instance'] : '';
            $wert = isset($c['state']['value']) ? $c['state']['value'] : null;
            if ($wert === null || !is_scalar($wert)) {
                continue;
            }
            if ($instanz === 'powerSwitch') {
                $werte['an'] = (int) $wert;
            } elseif ($instanz === 'brightness') {
                $werte['hell'] = (int) $wert;
            } elseif ($instanz === 'colorTemperatureK') {
                $werte['kelvin'] = (int) $wert;
            } elseif ($instanz === 'colorRgb') {
                $z = (int) $wert;
                $werte['r'] = ($z >> 16) & 0xFF;
                $werte['g'] = ($z >> 8) & 0xFF;
                $werte['b'] = $z & 0xFF;
            }
        }
        $werte['roh'] = substr((string) json_encode($caps), 0, 600);
        $treffer[$nr] = $werte;
    }
    return $treffer;
}

/** Die Nummern der Geraete einer Art - wer in einer Runde gefragt wird (M1). */
function gv_nummern_der_art($geraete, $art)
{
    $n = array();
    foreach ($geraete as $nr => $g) {
        if ($g['art'] === $art) {
            $n[$nr] = true;
        }
    }
    return $n;
}

/** Meldete die Cloud in dieser Runde die Anfragegrenze ($sperre: Ende der Sperre davor), gelten nur die Leuchten als gefragt, die geantwortet haben. */
function gv_cloud_gefragt($nummern, $treffer, $sperre)
{
    return gv_cloud_sperre_lesen() === $sperre ? $nummern : array_intersect_key($nummern, $treffer);
}

/**
 * Das Abbild fuer Endpunkt und Oberflaeche schreiben und veroeffentlichen.
 *
 * $gefragt traegt die Nummern der Geraete, die in DIESER Runde gefragt
 * wurden (M1). Nur sie zaehlen ohne Antwort als Fehlversuch; alle uebrigen
 * behalten ihren Eintrag, und ok/fehler_folge werden nur ueber die gefragten
 * gebildet. Bis 0.9.22 fuehrte jede LAN-Runde ein Cloud-Geraet als
 * Fehlversuch: fehl stieg bis etwa 10, und MQTT meldete die gesunde Leuchte
 * die meiste Zeit als nicht erreichbar (govee_agenten/code Befund 4,
 * govee_agenten/mqtt Befund 1).
 */
function gv_abbild_schreiben($treffer, $gefragt)
{
    $p = gv_paths();
    $cfg = gv_config();
    $alt = gv_loxone();
    $altg = isset($alt['geraete']) && is_array($alt['geraete']) ? $alt['geraete'] : array();
    $cloud = !empty($cfg['cloud_ein']) && trim((string) gv_geheim()['cloud_key']) !== '';
    if (!$cloud) { gv_ansage_flanke('konto', null); }

    $fehl_alt = array_column($altg, 'fehl', 'name');
    $neu = array();
    $ok_gesamt = 0;
    $gefragt_n = 0;
    foreach (gv_geraete() as $nr => $g) {
        $z = isset($treffer[$nr]) ? $treffer[$nr] : null;
        if ($z !== null || isset($gefragt[$nr])) {
            $gefragt_n++;
        }
        if ($z !== null) {
            $ok_gesamt++;
            $eintrag = array_merge(array(
                'name'  => $g['name'],
                'art'   => $g['art'],
                'ip'    => $g['ip'],
                'sku'   => $g['sku'],
                'pixel' => $g['pixel'],
                'ok'    => 1,
                'ts'    => time(),
                'fehl'  => 0,
            ), $z);
            $eintrag['hex'] = ($z['r'] === null || $z['g'] === null || $z['b'] === null)
                ? null : sprintf('%02X%02X%02X', $z['r'], $z['g'], $z['b']);
        } else {
            /* Kein neuer Wert: den alten behalten und ihn ausdruecklich als
             * alt kennzeichnen. Eine erfundene 0 waere eine stille
             * Falschaussage - in der Loxone-App saehe alles normal aus. */
            $vorher = isset($altg[$nr]) && is_array($altg[$nr]) ? $altg[$nr] : array();
            if (isset($fehl_alt[$g['name']])) { $vorher['fehl'] = $fehl_alt[$g['name']]; }     // wie die Meldung am Namen: eine neu angelegte Zeile derselben Leuchte zaehlt weiter
            $wer = array('name' => $g['name'], 'art' => $g['art'], 'ip' => $g['ip'], 'sku' => $g['sku'], 'pixel' => $g['pixel']);
            $eintrag = array_merge(array(
                'an' => null, 'hell' => null, 'kelvin' => null,
                'r' => null, 'g' => null, 'b' => null, 'hex' => null, 'ts' => 0,
            ), $vorher, $wer);
            if (isset($gefragt[$nr])) {
                $eintrag['ok'] = 0;
                /* Zaehler fehlgeschlagener Abrufe IN FOLGE. Er trennt "hakt
                 * kurz" von "seit Stunden tot"; in Loxone will man die Meldung
                 * erst beim zweiten oder dritten Fehlversuch. Zurueckgesetzt
                 * wird er nur, wenn wirklich Werte kamen. */
                $eintrag['fehl'] = (isset($vorher['fehl']) ? (int) $vorher['fehl'] : 0) + 1;
            } else {
                /* In dieser Runde nicht gefragt (M1): kein Fehlversuch. */
                $eintrag['ok'] = isset($vorher['ok']) ? (int) $vorher['ok'] : 0;
                $eintrag['fehl'] = isset($vorher['fehl']) ? (int) $vorher['fehl'] : 0;
            }
            /* 'alter' steht nicht mehr in der Datei: es wird beim LESEN
             * gerechnet (gv_werte). Ein Wert aus einer aelteren Fassung wird
             * hier entfernt, damit nicht zwei Wahrheiten nebeneinander stehen. */
            unset($eintrag['alter']);
        }
        /* Die Leuchte als Ansage: drei Fehlversuche in Folge und 30 Minuten Dauer; der Name des Nutzers, nie SKU oder Adresse.
         * Eine Cloud-Leuchte ohne Cloud oder hinterlegten Schluessel wird nicht gefragt: null setzt still zurueck. */
        $aus = $g['art'] === 'cloud' && !$cloud;
        if ($aus || $z !== null || isset($gefragt[$nr])) { gv_ansage_flanke('geraet', $aus ? null : !empty($eintrag['fehl']) && (int) $eintrag['fehl'] >= 3, $g['name'], 1800, null, max(600, gv_altersgrenze($cfg, $g['art']))); }
        $neu[$nr] = $eintrag;
    }
    foreach (array_diff(array_column($altg, 'name'), array_column($neu, 'name')) as $weg) { gv_ansage_flanke('geraet', null, $weg); }     // entfernt oder umbenannt

    /* Der Zeitstempel wird NUR bei Erfolg aufgefrischt. Vorher stand hier
     * bedingungslos time(); gv_alter() lieferte damit dauerhaft fast 0, auch
     * wenn seit Stunden keine Leuchte mehr geantwortet hatte - die Kachel
     * "Letzter Abruf" mass nur noch, dass der Dienst lebt. Dass er lebt,
     * beantwortet das Lebenszeichen in zustand.json, und zwar getrennt.
     *
     * ok und fehler_folge nur ueber die gefragten Geraete (M1); wurde keines
     * gefragt, bleiben beide stehen. */
    $ts_alt = isset($alt['ts']) ? (int) $alt['ts'] : 0;
    if ($gefragt_n > 0) {
        $ok_neu = $ok_gesamt > 0 ? 1 : 0;
        $fehler_folge = $ok_gesamt > 0
            ? 0
            : ((isset($alt['fehler_folge']) ? (int) $alt['fehler_folge'] : 0) + 1);
    } else {
        $ok_neu = isset($alt['ok']) ? (int) $alt['ok'] : 0;
        $fehler_folge = isset($alt['fehler_folge']) ? (int) $alt['fehler_folge'] : 0;
    }
    gv_abbild_datei('loxone', array(
        'ts'           => $ok_gesamt > 0 ? time() : $ts_alt,
        'ok'           => $ok_neu,
        'fehler_folge' => $fehler_folge,
        'geraete'      => $neu,
    ));

    gv_verlauf_merken($neu, $gefragt, time());

    if (!empty($cfg['mqtt_ein'])) {
        /* Der Herzschlag 'ts' aendert sich in jeder Runde und geht deshalb in
         * jeder hinaus, auch waehrend einer Stoerung; alles andere nur, wenn
         * es sich geaendert hat, und im vollen Satz (M6). Die Paare baut
         * gv_mqtt_paare() - dieselbe Funktion, gegen die der Reiter Test die
         * Themenliste haelt (M4). */
        $jetzt = time();
        $praefix = trim((string) $cfg['mqtt_topic'], '/');
        gv_praefix_haus_melden($cfg);   // 0.9.47: Praefix im gemeinsamen Bereich? melden, nicht anhalten
        $paare = gv_mqtt_paare($neu, array('ok' => $ok_neu, 'geraete' => count($neu),
            'fehler_folge' => $fehler_folge, 'zaehler' => gv_zaehler()), $cfg, $jetzt);
        list($weg_paare, $weg_leeren, $weg_nummern) = gv_mqtt_entfernte($neu, $cfg);
        if (gv_mqtt_runde_senden($paare, $weg_paare, $weg_leeren, $praefix, $jetzt) && $weg_nummern) {
            gv_mqtt_entfernte($neu, $cfg, $weg_nummern);
        }
    }
    return $ok_gesamt;
}

/**
 * Entfernte Geraete (M7): jede Nummer bis nr_hoechste, die nicht mehr in der
 * Liste steht, meldet EINMAL je Dienstlauf erreichbar 0, alter -1, fehl -1 -
 * wie der Endpunkt fuer ein unbekanntes Geraet -, und ihre zurueckbehaltenen
 * Themen werden abgeraeumt. Bis 0.9.22 verstummte ein entferntes Geraet
 * einfach; Loxone behielt erreichbar 1 und den letzten Zustand
 * (govee_agenten/mqtt, Befund 7).
 *
 * Mit $gemeldet (Liste der Nummern) wird nur vermerkt, dass die Meldung
 * hinausging - erst nach gelungenem Versand.
 * Rueckgabe: array(Paare, zu leerende Themen, Nummern).
 */
function gv_mqtt_entfernte($neu, $cfg, $gemeldet = null)
{
    static $schon = array();
    if ($gemeldet !== null) {
        foreach ($gemeldet as $nr) {
            $schon[(int) $nr] = true;
        }
        return null;
    }
    $hoechste = isset($cfg['nr_hoechste']) ? (int) $cfg['nr_hoechste'] : 0;
    foreach (array_keys($neu) as $nr) {
        $hoechste = max($hoechste, (int) $nr);
    }
    $paare = array();
    $leeren = array();
    $nummern = array();
    for ($nr = 1; $nr <= min(999, $hoechste); $nr++) {
        if (isset($neu[$nr])) {
            unset($schon[$nr]);
            continue;
        }
        if (isset($schon[$nr])) {
            continue;
        }
        $nummern[] = $nr;
        $pfx = 'geraet' . $nr . '/';
        $paare[$pfx . 'erreichbar'] = 0;
        $paare[$pfx . 'alter'] = -1;
        $paare[$pfx . 'fehl'] = -1;
        foreach (array_keys(gv_mqtt_themen()) as $t) {
            if (strpos($t, 'geraetN/') === 0 && gv_mqtt_retain($t)) {
                $leeren[] = $pfx . substr($t, 8);
            }
        }
    }
    return array($paare, $leeren, $nummern);
}

/**
 * Nur Aenderungen senden (M6): der volle Satz beim Start des Dienstes und
 * alle 30 Minuten, dazwischen nur, was sich gegenueber dem zuletzt
 * GESENDETEN Wert geaendert hat. Gemerkt wird erst nach gelungenem Versand
 * und je Praefix - ein neues Praefix bekommt sofort den vollen Satz. $immer
 * geht ungefiltert hinaus (entfernte Geraete, M7). Bis 0.9.22 ging in jeder
 * Runde der volle Satz hinaus, ohne Pause: 27 Datagramme in 0,26 ms
 * (govee_agenten/mqtt, Befund 6).
 */
function gv_mqtt_runde_senden($paare, $immer, $leeren, $praefix, $jetzt)
{
    static $letzte = array();
    static $voll = 0;
    static $fuer = null;
    $voll_jetzt = ($fuer !== $praefix || $voll === 0 || $jetzt - $voll >= 1800);
    if ($voll_jetzt) {
        $letzte = array();
    }
    $raus = array();
    foreach ($paare as $k => $v) {
        if ($v === null || $v === '') {
            continue;
        }
        if (array_key_exists($k, $letzte) && $letzte[$k] === gv_mqtt_wert_saeubern($v)) {
            continue;
        }
        $raus[$k] = $v;
    }
    foreach ($immer as $k => $v) {
        $raus[$k] = $v;
    }
    if (!$raus && !$leeren) {
        return true;
    }
    if (!gv_mqtt_senden($raus, $praefix, $leeren)) {
        return false;
    }
    if ($voll_jetzt) {
        $voll = $jetzt;
        $fuer = $praefix;
    }
    foreach ($raus as $k => $v) {
        $letzte[$k] = gv_mqtt_wert_saeubern($v);
    }
    foreach ($leeren as $k) {
        unset($letzte[$k]);
    }
    return true;
}

/* ==================================================================
 * Befehle aus der Warteschlange
 * ================================================================== */

/* $teil (0.9.34): geraet=alle, nicht jede Leuchte hat bestaetigt; gv_befehl_absetzen() gibt es als dritten Wert weiter. */
function gv_antwort($kennung, $ok, $meldung, $teil = 0)
{
    $ordner = gv_paths()['datadir'] . '/antworten';
    @mkdir($ordner, 0775, true);
    gv_json_schreiben($ordner . '/' . $kennung . '.json',
        array('ok' => (int) $ok, 'meldung' => (string) $meldung, 'ts' => time(), 'teil' => $teil ? 1 : 0));
}

/**
 * Darf aktion=abruf jetzt die Cloud fragen? Rueckgabe: 0 = ja (und der Lauf ist vermerkt), sonst die Sekunden bis dahin.
 * Zwischen zwei Abrufen mindestens 60 s (0.9.34): die Zustandsabfrage zaehlt je Geraet gegen das Kontingent, und ein
 * Abruf-Baustein in Loxone kann im Sekundentakt kommen. Ein Uhrsprung zurueck bremst nicht.
 */
function gv_abruf_cloud_warten($jetzt)
{
    static $letzter = 0;
    $seit = $jetzt - $letzter;
    if ($letzter > 0 && $seit >= 0 && $seit < 60) {
        return 60 - $seit;
    }
    $letzter = $jetzt;
    return 0;
}


/** Rueckgabe: array(ok, Meldung) */
function gv_befehl_ausfuehren($b, $horcher)
{
    $cfg = gv_config();
    $aktion = isset($b['aktion']) ? (string) $b['aktion'] : '';

    if ($aktion === 'abruf') {
        $alle_g = gv_geraete();
        $treffer = gv_runde($horcher, $alle_g, 2);
        $gefragt = gv_nummern_der_art($alle_g, 'lan');
        /* 0.9.34: auch die Cloud-Leuchten. Bis 0.9.33 fragte der Abruf nur das LAN: Eine Nur-Cloud-Anlage meldete immer
         * "Kein Geraet hat geantwortet", obwohl die Cloud antwortete. In $gefragt steht eine Cloud-Leuchte nur, wenn sie
         * wirklich gefragt wurde (M1): ein uebersprungener Lauf ist kein Fehlversuch, wie im Takt der Hauptschleife. */
        $cloud_nr = gv_nummern_der_art($alle_g, 'cloud');
        $hinweis = '';
        $uebersprungen = false;
        if ($cloud_nr) {
            if (empty($cfg['cloud_ein'])) {
                $hinweis = ' Die Cloud ist ausgeschaltet - Cloud-Leuchten wurden nicht gefragt.';
            } elseif (gv_cloud_sperre_lesen() > time()) {
                $uebersprungen = true;
                $hinweis = ' Cloud-Leuchten nicht gefragt: Kontingent, bis ' . date('H:i:s', gv_cloud_sperre_lesen()) . '.';
            } else {
                $warten = gv_abruf_cloud_warten(time());
                if ($warten > 0) {
                    $uebersprungen = true;
                    $hinweis = ' Cloud-Leuchten nicht gefragt: Der letzte Abruf ist keine 60 s her (noch ' . $warten
                        . ' s, schont das Kontingent).';
                } else {
                    $sperre = gv_cloud_sperre_lesen();
                    $treffer = array_replace($treffer, gv_runde_cloud($alle_g));
                    $gefragt = $gefragt + gv_cloud_gefragt($cloud_nr, $treffer, $sperre);
                    if (gv_cloud_sperre_lesen() !== $sperre) {
                        $uebersprungen = true;
                        $hinweis = ' Cloud: Kontingent, bis ' . date('H:i:s', gv_cloud_sperre_lesen()) . ' wird nicht abgerufen.';
                    }
                }
            }
        }
        /* Wie die Hauptschleife: zuerst das Lebenszeichen, dann das Abbild. */
        gv_zustand_schreiben('', true);
        $n = gv_abbild_schreiben($treffer, $gefragt);
        if ($n > 0) {
            return array(1, $n . ' Geraet(e) haben geantwortet.' . $hinweis);
        }
        /* Niemand gefragt, weil der Lauf nur uebersprungen wurde: das ist keine Absage (die Werte bleiben). */
        if (!$gefragt && $uebersprungen) {
            return array(1, ltrim($hinweis));
        }
        return array(0, 'Kein Geraet hat geantwortet.' . $hinweis);
    }

    if ($aktion === 'suche') {
        /* Der Dienst haelt den Antwortport, also sucht auch er. */
        $frage = gv_msg('scan', array('account_topic' => 'reserve'));
        list($ok, $fehler) = gv_udp_senden(GV_MULTICAST, GV_PORT_SUCHE, $frage);
        if (!$ok) {
            return array(0, $fehler);
        }
        $liste = array();
        foreach (gv_udp_horchen($horcher, 3, 60) as $a) {
            $m = isset($a['json']['msg']) && is_array($a['json']['msg']) ? $a['json']['msg'] : array();
            if (!isset($m['cmd']) || $m['cmd'] !== 'scan') {
                continue;
            }
            $d = isset($m['data']) && is_array($m['data']) ? $m['data'] : array();
            $ip = isset($d['ip']) ? (string) $d['ip'] : $a['von'];
            $liste[$ip] = array(
                'ip'       => $ip,
                'sku'      => isset($d['sku']) ? (string) $d['sku'] : '',
                'device'   => isset($d['device']) ? (string) $d['device'] : '',
                'hardware' => isset($d['bleVersionHard']) ? (string) $d['bleVersionHard'] : '',
                'software' => isset($d['bleVersionSoft']) ? (string) $d['bleVersionSoft'] : '',
            );
        }
        ksort($liste);
        gv_json_schreiben(gv_paths()['datadir'] . '/gefunden.json',
            array('ts' => time(), 'liste' => array_values($liste)));
        return array(count($liste) > 0 ? 1 : 0, count($liste) > 0
            ? (count($liste) . ' Geraet(e) gefunden.')
            : 'Es hat sich kein Geraet gemeldet. Steht LAN Control in der Govee-App auf ein?');
    }

    /* Ab hier wird geschaltet. */
    if (empty($cfg['steuerung_ein'])) {
        return array(0, 'Schreibende Befehle sind gesperrt (Reiter Einstellungen).');
    }
    /* Gruppenbefehl: an alle eingerichteten Leuchten. Gemeldet wird je Geraet,
     * nicht pauschal - ein "ok" fuer acht Leuchten, von denen zwei nicht
     * antworten, waere eine stille Falschaussage. */
    if (isset($b['geraet']) && (string) $b['geraet'] === 'alle') {
        $alle = gv_geraete();
        if (!$alle) {
            return array(0, 'Es ist kein Geraet eingerichtet.');
        }
        $teile = array();
        $gut = 0;
        foreach ($alle as $n => $unused) {
            $einzeln = $b;
            $einzeln['geraet'] = (int) $n;
            list($o, $m) = gv_befehl_ausfuehren($einzeln, $horcher);
            if ((int) $o === 1) {
                $gut++;
            }
            $teile[] = $n . ': ' . $m;
        }
        /* Dritter Wert (0.9.34): teil. Die Befehlsbremse merkt nur, was ALLE bestaetigt haben (gv_befehl_annehmen()). */
        return array($gut > 0 ? 1 : 0,
            $gut . ' von ' . count($alle) . ' Geraeten angenommen. ' . implode(' | ', $teile),
            ($gut > 0 && $gut < count($alle)) ? 1 : 0);
    }

    $nr = isset($b['geraet']) ? (int) $b['geraet'] : 1;
    $g = gv_geraet($nr);
    if ($g === null) {
        return array(0, 'Geraet ' . $nr . ' ist nicht eingerichtet.');
    }

    /* Pflichtangaben und Nachrichtenbau stehen in der Bibliothek - der
     * Trockenlauf im Reiter Test ruft dieselben zwei Funktionen auf und
     * zeigt damit genau das, was hier hinausgeht. Zwei Kopien derselben
     * Logik laufen zwangslaeufig auseinander. */
    list($pok, $pmeldung) = gv_befehl_pruefen($aktion, $b);
    if (!$pok) {
        return array(0, $pmeldung);
    }

    /* --- Cloud-Geraete koennen nur die Grundbefehle --- */
    if ($g['art'] === 'cloud') {
        return gv_befehl_cloud($g, $aktion, $b);
    }

    list($nachricht, $bmeldung) = gv_nachricht_bauen($aktion, $g, $b, $cfg);
    if ($nachricht === null) {
        return array(0, $bmeldung);
    }

    /* 0.9.34: ein eingetragener Name wird aufgeloest wie in gv_runde(). Bis 0.9.33 ging er ungeprueft an den Sender, und der
     * Fehlertext des Sockets sagte nicht, woran es lag. */
    $ziel = gv_adresse_aufloesen($g['ip']);
    if ($ziel === '') {
        return array(0, 'Die Adresse von ' . $g['name'] . ' (' . $g['ip'] . ') ist nicht aufloesbar - nichts gesendet.');
    }
    list($ok, $fehler) = gv_udp_senden($ziel, GV_PORT_BEFEHL, $nachricht);
    if (!$ok) {
        return array(0, $fehler);
    }
    gv_soll_merken($nr, $b, $nachricht);
    /* Gesendet ist nicht bestaetigt: UDP kennt keine Quittung, und die
     * Govee-Leuchten antworten auf Steuerbefehle nicht. Genau das steht in
     * der Meldung - ein "erledigt", das niemand geprueft hat, waere gelogen.
     *
     * Und der Verweis auf die Statusabfrage gilt nicht fuer alles: devStatus
     * meldet onOff, brightness, color und colorTem - eine BETRIEBSART meldet
     * es nicht. Am 05.09.2026 an einer H61A8 gemessen: Helligkeit 100 -> 40
     * und Farbe FF0113 -> 00FF00 standen binnen Sekunden in der Antwort;
     * Szenenkennung und Musikbetrieb aenderten sie ueberhaupt nicht, auch
     * nicht bei fuenf Abfragen im Vier-Sekunden-Takt. Auf eine Probe zu
     * verweisen, die nichts sehen kann, ist derselbe Fehler wie ein
     * ungeprueftes "erledigt". */
    $stille = in_array($aktion, GV_STILLE_BEFEHLE, true);
    return array(1, 'An ' . $g['name'] . ' (' . $g['ip'] . ') gesendet. '
        . 'UDP quittiert nicht; '
        . ($stille
            ? 'und die Statusabfrage zeigt diese Betriebsart nicht - ob sie angekommen ist, '
              . 'sieht nur, wer auf die Leuchte schaut.'
            : 'ob es angekommen ist, zeigt die naechste Statusabfrage.'));
}

/* ==================================================================
 * Nachsenden
 *
 * Geht das UDP-Paket eines Befehls verloren, blieb die Leuchte bisher, wie sie
 * war, und die Befehlsbremse hielt die Wiederholung 60 s lang zurueck. Deshalb
 * wird jeder Sollwert (ein, aus, hell, kelvin, farbe) GV_SOLL_RUHE Sekunden
 * nach dem letzten Befehl an die Leuchte einmal mit devStatus verglichen und
 * bei Abweichung oder ohne Antwort nachgesendet, hoechstens GV_SOLL_NACH mal.
 * Bestaetigt ist erledigt: Wer danach in der Govee-App schaltet, wird nicht
 * ueberstimmt. Szenen, Musik und Segmente zeigt devStatus nicht; sie werden
 * nicht nachgesendet.
 * ================================================================== */
define('GV_SOLL_RUHE', 3);
define('GV_SOLL_NACH', 2);
$gv_soll = array();     // Nummer => offen (Groesse => Wert und Nachricht), ts, nach

/** Einen gesendeten Befehl zur Pruefung vormerken. */
function gv_soll_merken($nr, array $b, $nachricht)
{
    global $gv_soll;
    $w = gv_bremse_wert($b);
    if ($w === null) {
        unset($gv_soll[$nr]);       // eine Szene loest alles ab, was noch offen war
        return;
    }
    list($groesse, $wert) = $w;
    if ($groesse === 'hell' && (int) $wert <= 0) {      // geht als "aus" hinaus, siehe gv_nachricht_bauen()
        $groesse = 'an';
        $wert = '0';
    }
    $offen = isset($gv_soll[$nr]) ? $gv_soll[$nr]['offen'] : array();
    if ($groesse === 'an' && $wert === '0') {
        $offen = array();
    } elseif (isset($offen['an']) && $offen['an']['wert'] === '0') {
        unset($offen['an']);        // hell, kelvin und farbe schalten eine Leuchte womoeglich ein
    }
    if ($groesse === 'kelvin' || $groesse === 'farbe') {
        unset($offen['kelvin'], $offen['farbe']);
    }
    unset($offen[$groesse]);        // der neueste Wert ans Ende: Die Reihenfolge bleibt die der Befehle
    $offen[$groesse] = array('wert' => $wert, 'nachricht' => $nachricht);
    $gv_soll[$nr] = array('offen' => $offen, 'ts' => microtime(true), 'nach' => 0);
}

/** Meldet die Leuchte den Sollwert? Ein Feld, das sie nicht liefert, laesst sich nicht pruefen und gilt als erfuellt. */
function gv_soll_erfuellt($groesse, $wert, $z)
{
    if ($groesse === 'farbe') {
        foreach (array('r', 'g', 'b') as $i => $k) {
            if ($z[$k] !== null && abs($z[$k] - hexdec(substr($wert, 2 * $i, 2))) > 5) {
                return false;
            }
        }
        return true;
    }
    /* Ein wenig Spielraum fuer Leuchten, die gerundet melden. */
    $spiel = array('an' => 0, 'hell' => 2, 'kelvin' => 100);
    return $z[$groesse] === null || abs($z[$groesse] - (int) $wert) <= $spiel[$groesse];
}

/** Die faelligen Leuchten fragen und nachsenden, was sie nicht melden. */
function gv_soll_pruefen($horcher)
{
    global $gv_soll;
    if (!$gv_soll) {
        return;
    }
    $cfg = gv_config();
    if (empty($cfg['steuerung_ein'])) {
        $gv_soll = array();
        return;
    }
    $alle = gv_geraete();
    $jetzt = microtime(true);
    $fragen = array();
    foreach ($gv_soll as $nr => $s) {
        if (!isset($alle[$nr]) || $alle[$nr]['art'] !== 'lan') {
            unset($gv_soll[$nr]);
        } elseif ($jetzt - $s['ts'] >= GV_SOLL_RUHE || $jetzt < $s['ts']) {     // auch nach einem Uhrsprung zurueck
            $fragen[$nr] = $alle[$nr];
        }
    }
    if (!$fragen) {
        return;
    }
    $treffer = gv_runde($horcher, $fragen, 1);
    foreach ($fragen as $nr => $g) {
        $z = isset($treffer[$nr]) ? $treffer[$nr] : null;
        $offen = $gv_soll[$nr]['offen'];
        $nach = $gv_soll[$nr]['nach'];
        if ($z !== null) {
            foreach ($offen as $groesse => $o) {
                if (gv_soll_erfuellt($groesse, $o['wert'], $z)) {
                    unset($offen[$groesse]);
                }
            }
            if ($z['an'] === 0 && !isset($offen['an'])) {
                $offen = array();   // eine ausgeschaltete Leuchte nimmt Helligkeit und Farbe womoeglich nicht an
            }
        }
        if (!$offen) {
            unset($gv_soll[$nr]);
            continue;
        }
        $was = $g['name'] . ' (' . $g['ip'] . '), ' . str_replace('an', 'ein/aus', implode(', ', array_keys($offen))) . ': '
             . ($z === null ? 'keine Antwort auf die Statusabfrage' : 'die Leuchte meldet einen anderen Stand');
        $ziel = gv_adresse_aufloesen($g['ip']);
        if ($nach >= GV_SOLL_NACH || $ziel === '') {
            unset($gv_soll[$nr]);
            gv_log_gebremst('soll_' . $nr, 'Nicht bestaetigt an ' . $was . '. Es wird nicht weiter nachgesendet.');
            continue;
        }
        foreach ($offen as $o) {
            gv_udp_senden($ziel, GV_PORT_BEFEHL, $o['nachricht']);
        }
        $gv_soll[$nr] = array('offen' => $offen, 'ts' => microtime(true), 'nach' => $nach + 1);
        $zeile = 'Nachgesendet (' . ($nach + 1) . ' von ' . GV_SOLL_NACH . ') an ' . $was . '.';
        if ($z === null) {
            gv_log_gebremst('soll_stumm_' . $nr, $zeile);       // eine stromlose Leuchte soll das Protokoll nicht fuellen
        } else {
            gv_log($zeile);
        }
    }
    if ($treffer) {
        gv_abbild_schreiben($treffer, array());     // wer antwortet, dessen Stand ist frisch; wer schweigt, zaehlt hier nicht als Fehlversuch
    }
}

/** Die Grundbefehle ueber die Cloud. Szenen und Segmente bleiben dem LAN vorbehalten. */
function gv_befehl_cloud($g, $aktion, $b)
{
    $cfg = gv_config();
    if (empty($cfg['cloud_ein'])) {
        return array(0, 'Die Cloud ist ausgeschaltet (Reiter Einstellungen).');
    }
    list($auftrag, $meldung) = gv_cloud_auftrag($aktion, $b);
    if ($auftrag === null) {
        return array(0, $meldung);
    }
    list($typ, $instanz, $wert) = $auftrag;
    list($antwort, $meldung) = gv_cloud_schalten($g['sku'], $g['device'], $typ, $instanz, $wert);
    if ($antwort === null) {
        return array(0, $meldung);
    }
    $code = isset($antwort['code']) ? (int) $antwort['code'] : 0;
    if ($code !== 200) {
        return array(0, 'Die Cloud meldet Code ' . $code . ': '
            . (isset($antwort['msg']) ? (string) $antwort['msg'] : 'ohne Begruendung'));
    }
    return array(1, 'Die Cloud hat den Befehl fuer ' . $g['name'] . ' angenommen.');
}

/**
 * Veraltete Auftraege beim Dienststart verwerfen.
 *
 * Bis 0.9.20 fuehrte ein frisch gestarteter Dienst jeden liegenden Auftrag
 * aus, gleich wie alt: ein "ein" aus dem Reiter Test, eingereiht ohne
 * laufenden Dienst, schaltete die Leuchte beim naechsten Start ungefragt (in
 * WSL gemessen, Pruefung-Govee-0.9.21, Faelle K4/K5). Seit 0.9.21 reiht
 * gv_befehl_absetzen() ohne Dienst gar nicht mehr ein; was trotzdem liegt
 * (Dienst starb zwischen Pruefung und Abholen, Datenordner zurueckgesichert),
 * faellt hier heraus.
 *
 * 60 s wie BatterieBMS 0.9.25 und ZendureSolarFlow 0.9.26 (Entscheidung des
 * Hausherrn vom 18.09.2026): wer einreiht, wartet hoechstens GV_WARTEN_WEB =
 * 10 s auf die Antwort. Ein Zeitpunkt mehr als 5 s in der Zukunft gilt
 * ebenfalls als veraltet; ohne lesbaren Zeitpunkt zaehlt die Aenderungszeit
 * der Datei. Nur beim Start; im Betrieb holt der Dienst jeden Auftrag im
 * naechsten Durchlauf ab.
 */
function gv_alte_befehle_verwerfen()
{
    $ordner = gv_warteschlange_ordner();
    $jetzt = time();
    clearstatcache();
    foreach (glob($ordner . '/*.json') ?: array() as $datei) {
        $b = gv_json_lesen($datei);
        $alter = gv_auftrag_alter($b, (int) @filemtime($datei), $jetzt);
        if (gv_auftrag_frisch($alter)) {
            continue;
        }
        @unlink($datei);
        gv_antwort(basename($datei, '.json'), 0, 'Beim Dienststart verworfen: veraltet.');
        gv_log('Warteschlange beim Start: Auftrag '
             . (isset($b['aktion']) ? preg_replace('/[^a-z0-9_]/i', '', (string) $b['aktion']) : '?')
             . ($alter === null ? ' ohne lesbaren Zeitpunkt' : ' ' . $alter . ' s alt')
             . ' - VERWORFEN, nicht ausgefuehrt.');
    }
}

/**
 * Upgrade von 0.9.29 und frueher (E1): Auftraege im alten Ordner befehle/ werden VERWORFEN, nicht uebernommen.
 * Gruende: purge_installation raeumt den Datenordner beim Upgrade ohnehin ab (Regeln/06), jeder Auftrag ist nach
 * 60 s veraltet (gv_alte_befehle_verwerfen()), und wer ihn einreihte, wartete hoechstens 10 s. Geraeumt werden
 * nur Dateien in der Form, die gv_befehl_absetzen() bis 0.9.29 schrieb (16 Hexzeichen .json bzw. .json.tmp) -
 * zustand.json, waechter.json, dienst.lock und mosquitto/ der Befehlsbruecke bleiben unberuehrt. Bei jedem Start;
 * nach dem ersten findet es nichts mehr.
 */
function gv_alte_warteschlange_raeumen()
{
    $n = 0;
    foreach (glob(gv_paths()['datadir'] . '/befehle/*') ?: array() as $datei) {
        if (is_file($datei) && preg_match('/^[0-9a-f]{16}\.json(\.tmp)?$/', basename($datei)) && @unlink($datei)) {
            $n++;
        }
    }
    if ($n > 0) {
        gv_log('Alte Warteschlange befehle/ (bis 0.9.29): ' . $n . ' Auftrag/Auftraege VERWORFEN, nicht ausgefuehrt - '
            . 'seit 0.9.30 liegt die Warteschlange unter warteschlange/.');
    }
}

/** Alter eines Auftrags in Sekunden aus seinem ts, sonst aus der Aenderungszeit der Datei; null = unbekannt. */
function gv_auftrag_alter($b, $mtime, $jetzt)
{
    $ts = (isset($b['ts']) && is_scalar($b['ts']) && preg_match('/^[0-9]{1,12}\z/', (string) $b['ts'])) ? (int) $b['ts'] : (int) $mtime;
    return $ts > 0 ? $jetzt - $ts : null;
}

function gv_auftrag_frisch($alter)
{
    return $alter !== null && $alter <= 60 && $alter >= -5;
}

/**
 * Die Warteschlange abarbeiten. Harte Obergrenze je Durchlauf. Ausgefuehrt wird nur ein Auftrag, der sich entfernen
 * liess - sonst liefe derselbe Befehl in jeder Runde wieder - und der nicht veraltet ist.
 */
function gv_warteschlange($horcher)
{
    $ordner = gv_warteschlange_ordner();
    $dateien = @glob($ordner . '/*.json');
    if (!$dateien) {
        return;
    }
    sort($dateien);
    $n = 0;
    foreach ($dateien as $datei) {
        if (++$n > 20) {
            gv_log_gebremst('queue_voll', 'Warteschlange: mehr als 20 Befehle auf einmal - '
                . 'der Rest kommt im naechsten Durchlauf.', 300);
            break;
        }
        $kennung = basename($datei, '.json');
        $b = gv_json_lesen($datei);
        $alter = gv_auftrag_alter($b, (int) @filemtime($datei), time());
        if (!@unlink($datei)) {
            gv_log_gebremst('queue_unlink', 'Warteschlange: ' . basename($datei) . ' laesst sich nicht entfernen - der Befehl '
                . 'wird NICHT ausgefuehrt. Rechte auf ' . $ordner . ' pruefen.', 300);
            continue;
        }
        if (!$b) {
            gv_antwort($kennung, 0, 'Der Befehl liess sich nicht lesen.');
            continue;
        }
        if (!gv_auftrag_frisch($alter)) {
            gv_antwort($kennung, 0, 'Verworfen: veraltet.');
            gv_log('Warteschlange: Auftrag ' . (isset($b['aktion']) && is_scalar($b['aktion']) ? preg_replace('/[^a-z0-9_]/i', '', (string) $b['aktion']) : '?')
                . ($alter === null ? ' ohne lesbaren Zeitpunkt' : ' ' . $alter . ' s alt') . ' - VERWORFEN, nicht ausgefuehrt.');
            continue;
        }
        $gv_erg = gv_befehl_ausfuehren($b, $horcher);
        $ok = $gv_erg[0];
        $meldung = $gv_erg[1];
        gv_antwort($kennung, $ok, $meldung, empty($gv_erg[2]) ? 0 : 1);
        gv_log('Befehl ' . (isset($b['aktion']) ? $b['aktion'] : '?')
            . ((isset($b['quelle']) && $b['quelle'] === 'mqtt') ? ' (ueber MQTT)' : '')
            . ' -> ' . ($ok ? 'ok' : 'abgelehnt') . ': ' . $meldung);
    }
}

/** Antwortdateien aufraeumen, die niemand abgeholt hat. */
function gv_aufraeumen()
{
    $dateien = @glob(gv_paths()['datadir'] . '/antworten/*.json');
    if (!$dateien) {
        return;
    }
    $jetzt = time();
    $n = 0;
    foreach ($dateien as $d) {
        if (++$n > 500) {
            break;
        }
        if ($jetzt - (int) @filemtime($d) > 300) {
            @unlink($d);
        }
    }
}

/* ==================================================================
 * Hauptschleife
 * ================================================================== */

$gv_letzte_runde = 0;
$gv_letzte_suche = 0;
$gv_letzte_cloud = 0;
$gv_runden = 0;
/* Seit 0.9.37 (Regeln/05): fehlende Vorgaben einmal in govee.json schreiben,
 * vor dem Lesen der Konfiguration der Runde. Einmal nach dem Start; liegt die
 * Marke der Aktualisierung noch (postupgrade.sh startet den Dienst vor dem
 * Wegraeumen), ruht es und wird in der naechsten Runde wiederholt, bis sie
 * gefallen ist. Geschrieben wird nur, wenn etwas fehlt, und nur in eine Datei
 * mit Aktionstoken (gv_config_vervollstaendigen() in gv_lib.php). */
$gv_vv_offen = true;

do {
    if ($gv_vv_offen) {
        $gv_vv = gv_dienst_pflege();
        $gv_vv_offen = ($gv_vv['stand'] === 'ruht');
    }
    /* bis 0.9.31 hiess dieses Feld $cfg: das LoxBerry-SDK ueberschreibt ein globales $cfg beim ersten Lesen von general.json (Ausfall MGiSmart 01.11.2026). */
    $gv_lauf_cfg = gv_config();
    $jetzt = time();

    /* Eine Schleife, ein Abbild, ein Versand (M6): faellt der Cloud-Takt in
     * dieselbe Schleife wie der LAN-Takt, gehen beide Ergebnisse gemeinsam
     * hinaus. Bis 0.9.22 fragte der Cloud-Takt die LAN-Leuchten ein zweites
     * Mal und sendete den vollen Satz ein zweites Mal. */
    $gv_treffer = array();
    $gv_gefragt = array();
    $gv_lan_lief = false;
    if ($jetzt - $gv_letzte_runde >= max(5, (int) $gv_lauf_cfg['intervall'])) {
        $gv_letzte_runde = $jetzt;
        $gv_alle = gv_geraete();
        $gv_treffer = gv_runde($gv_horcher, $gv_alle, 2);
        $gv_gefragt = gv_nummern_der_art($gv_alle, 'lan');
        $gv_lan_lief = true;
    }

    if ((int) $gv_lauf_cfg['suchtakt'] > 0 && $jetzt - $gv_letzte_suche >= (int) $gv_lauf_cfg['suchtakt'] * 60) {
        $gv_letzte_suche = $jetzt;
        gv_befehl_ausfuehren(array('aktion' => 'suche'), $gv_horcher);
    }

    if (!empty($gv_lauf_cfg['cloud_ein']) && $jetzt - $gv_letzte_cloud >= max(1, (int) $gv_lauf_cfg['cloud_takt']) * 60) {
        $gv_letzte_cloud = $jetzt;
        if (gv_cloud_sperre_lesen() > $jetzt) {
            /* Ein uebersprungener Lauf ist KEIN Fehler: er ruehrt den Zustand
             * nicht an und sendet kein Lebenszeichen mit ok=0, sonst saehe ein
             * gestreckter Takt in Loxone aus wie ein Ausfall. */
            gv_log_gebremst('cloud_sperre', 'Cloud: Kontingent, bis '
                . date('H:i:s', gv_cloud_sperre_lesen()) . ' wird nicht abgerufen.', 600);
        } else {
            $gv_kontingent = gv_cloud_sperre_lesen();
            list($antwort, $meldung) = gv_cloud_geraete();
            /* Eine Kontingentsperre ist kein Ausfall, auch nicht der Abruf, der sie ausloest; ein fehlender Schluessel ebenso wenig. */
            if (gv_cloud_sperre_lesen() === $gv_kontingent && trim((string) gv_geheim()['cloud_key']) !== '') {
                gv_ansage_flanke('konto', $antwort === null, '', 1800, null, max(600, gv_altersgrenze($gv_lauf_cfg, 'cloud')));
            }
            if ($antwort === null) {
                gv_log_gebremst('cloud', 'Cloud: ' . $meldung);
            } else {
                gv_json_schreiben($gv_p['datadir'] . '/cloud.json',
                    array('ts' => time(), 'antwort' => $antwort));
            }
            /* Und der Zustand je Cloud-Geraet - der Grund, warum es diesen
             * Takt ueberhaupt gibt. */
            $gv_alle = gv_geraete();
            $gv_treffer = array_replace($gv_treffer, gv_runde_cloud($gv_alle));
            $gv_gefragt = $gv_gefragt + gv_cloud_gefragt(gv_nummern_der_art($gv_alle, 'cloud'), $gv_treffer, $gv_kontingent);
        }
    }

    /* Zuerst das Lebenszeichen, dann das Abbild (seit 0.9.30, Entwurf gv 2.2): sonst ginge ueber MQTT immer der
     * Rundenzaehler der Vorrunde hinaus. Wirkung auf zustand.json und Abbild keine - beides in derselben Schleife. */
    if ($gv_lan_lief) {
        gv_zustand_schreiben('', true);
    }
    if ($gv_lan_lief || $gv_gefragt) {
        gv_abbild_schreiben($gv_treffer, $gv_gefragt);
    }

    gv_warteschlange($gv_horcher);
    gv_soll_pruefen($gv_horcher);

    if (++$gv_runden % 600 === 0) {
        gv_aufraeumen();
    }

    if ($gv_einmal) {
        break;
    }
    usleep(200000);
} while ($gv_laeuft);

fclose($gv_horcher);
gv_log('Dienst beendet.');
exit(0);
