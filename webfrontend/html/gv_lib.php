<?php
require_once __DIR__ . '/sprachausgabe.php';     // Stamm, fuer die Vorgaben der Sprachansagen schon beim ersten Lesen der Konfiguration
require_once __DIR__ . '/meldung.php';     // Statusmeldungen an SignalBot (seit 0.9.47)
require_once __DIR__ . '/sicherung.php';         // 0.9.42: gemeinsames Sicherungsmodul (Abschrift der Stammfassung)
require_once __DIR__ . '/schaubild.php';
require_once __DIR__ . '/haus_bereiche.php';     // gemeinsame Bereiche unter haus/ (seit 0.9.47, Regeln/07)
require_once __DIR__ . '/uhrabgleich.php';   // gemeinsames Uhrmodul (Frage 95), Abschrift von Werkzeuge/gemeinsam/uhrabgleich.php
require_once __DIR__ . '/gesund.php';
/**
 * Govee - gemeinsame Bibliothek
 *
 * Liegt unter webfrontend/html/, weil der Miniserver-Endpunkt sie ebenso
 * braucht wie die Oberflaeche und der Dienst. So gibt es EINE Datei statt
 * dreier Kopien, die auseinanderlaufen.
 *
 * ------------------------------------------------------------------
 * Die drei Wege zu einer Govee-Leuchte
 * ------------------------------------------------------------------
 *
 *   LAN     Die eigentliche Betriebsart. In der Govee-App muss unter
 *           Geraeteeinstellungen "LAN Control" eingeschaltet sein. Danach
 *           spricht das Geraet UDP:
 *             4001  Multicast 239.255.255.250 - Gearaetesuche (scan)
 *             4002  der Port, auf dem das Geraet ANTWORTET (beim Anfragenden)
 *             4003  der Port, auf dem das Geraet Befehle ENTGEGENNIMMT
 *           Befehlsvorrat der dokumentierten Schnittstelle: turn, brightness,
 *           colorwc, devStatus. Quelle: die Herstelleranleitung
 *           https://app-h5.govee.com/user-manual/wlan-guide
 *
 *   ptReal  Ein vom Hersteller nicht dokumentierter Befehl derselben
 *           LAN-Schnittstelle. Er nimmt die BLE-Befehle entgegen, die die
 *           Govee-App sonst per Bluetooth schickt - base64-kodiert:
 *             {"msg":{"cmd":"ptReal","data":{"command":[CMD, CMD, ...]}}}
 *           Damit werden Szenen, Musikbetrieb und die Segment-/Pixelsteuerung
 *           erreichbar, die die dokumentierte Schnittstelle nicht kennt.
 *           Quelle: loxforum.com, Beitrag 446672 von MarkusCosi
 *           (Govee: BLE > local API - Segmentsteuerung / Szenen).
 *
 *   Cloud   Die offizielle Entwicklerschnittstelle mit API-Schluessel:
 *             https://openapi.api.govee.com/router/api/v1/...
 *           Nur fuer Geraete gedacht, die kein LAN Control koennen. Sie
 *           braucht Internet, ein Govee-Konto und unterliegt einer
 *           Anfragegrenze. Quelle: developer.govee.com/reference
 *
 * ------------------------------------------------------------------
 * Warum die ptReal-Bauteile hier nachgebaut und nicht abgeschrieben sind
 * ------------------------------------------------------------------
 *
 * Jeder ptReal-Befehl ist ein 20 Byte langer Block: 19 Nutzbytes, dahinter
 * eine XOR-Pruefsumme ueber genau diese 19 Bytes, das Ganze base64-kodiert.
 * Laengere Befehle werden auf mehrere solcher Bloecke verteilt (a3-Pakete).
 *
 * Nachgebaute Protokolle werden gegen das Original gemessen, nicht gegen die
 * eigene Vorstellung davon (Hausregel). gv_selbsttest_faelle() enthaelt
 * deshalb 25 Faelle, deren Sollwert im Forumsbeitrag steht - vom einfachen
 * Ein/Aus ueber die Szene "Aurora" bis zu allen fuenfzehn Stufen des
 * Prozentbalkens; dazu kommen die 14 Eintraege des Szenenkatalogs, macht 39.
 * Der Knopf "Selbsttest" im Reiter Test rechnet sie durch und vergleicht
 * Zeichen fuer Zeichen. Am 20.08.2026 stimmten alle 39, unter PHP 7.4.
 *
 * Die Zahl stand hier bis 0.9.8 als 34 - das Programm gab damals schon 39
 * aus. Eine Zahl im Kommentar, die der eigenen Ausgabe widerspricht, schickt
 * den naechsten Leser auf die falsche Faehrte.
 *
 * Praefix 'gv_', weil LBWeb::lbheader() SDK-Globale setzt.
 * Kompatibel mit PHP 7.4 und PHP 8.x (LoxBerry 3.x/4.x).
 */

if (!function_exists('gv_e')) {
    function gv_e($s)
    {
        return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    }
}

/* Die Ports der Govee-LAN-Schnittstelle. Sie sind fest, nicht einstellbar. */
define('GV_PORT_SUCHE',   4001);
define('GV_PORT_ANTWORT', 4002);
define('GV_PORT_BEFEHL',  4003);
define('GV_MULTICAST',    '239.255.255.250');

/* Adresse der offiziellen Entwicklerschnittstelle. */
define('GV_CLOUD', 'https://openapi.api.govee.com');

/* Die Fassung wird GELESEN, nicht eingetragen (C9, Durchgang 29.09.2026):
 * bis 0.9.22 stand im User-Agent fest 0.9.9. Quelle wie bei LoxBerry selbst:
 * die Plugin-Datenbank ueber den ORDNERNAMEN (Regeln/03; der MD5-Schluessel
 * darin aendert sich mit Autor und Name), ersatzweise die plugin.cfg (nur im
 * ausgepackten Archiv vorhanden), sonst leer - eine geratene Nummer waere
 * schlechter als keine. Bauform wp_fassung() aus WaermepumpeCloud 0.9.25. */
function gv_fassung()
{
    static $f = null;
    if ($f !== null) {
        return $f;
    }
    $f = '';
    $p = gv_paths();
    if ($p['home'] !== '') {
        $db = $p['home'] . '/data/system/plugindatabase.json';
        $d = is_file($db) ? json_decode((string) @file_get_contents($db), true) : null;
        if (is_array($d) && isset($d['plugins']) && is_array($d['plugins'])) {
            foreach ($d['plugins'] as $e) {
                if (is_array($e) && isset($e['folder'], $e['version']) && $e['folder'] === $p['plugin']
                    && is_scalar($e['version'])) {
                    $f = trim((string) $e['version']);
                    break;
                }
            }
        }
    }
    if ($f === '') {
        $k = dirname(dirname(__DIR__)) . '/plugin.cfg';
        $roh = is_readable($k) ? (string) @file_get_contents($k) : '';
        if (preg_match('/^\s*VERSION\s*=\s*([0-9][0-9A-Za-z.\-]*)\s*$/m', $roh, $m)) {
            $f = $m[1];
        }
    }
    return $f;
}


/* Den LoxBerry-Wurzelordner ohne festen Systempfad bestimmen.
 *
 * Vom eigenen Ablageort aufwaerts, bis ein Verzeichnis gefunden ist, das
 * config/plugins, webfrontend UND config/system/general.json enthaelt. Das
 * trifft die uebliche Installation genauso wie eine an einem anderen Ort -
 * und es trifft auch den Fall, dass das Plugin noch als entpacktes Archiv
 * daliegt (dann findet es nichts und gibt einen Leerstring zurueck, was der
 * Aufrufer ohnehin abfangen muss).
 *
 * general.json ist die dritte Bedingung seit dem Raumklima-Vorfall
 * (Regeln/06): ein Rest aus Pruefstaenden traegt config/plugins und
 * webfrontend, eine LoxBerry-Wurzel traegt immer auch general.json. Bis 0.9.19
 * fehlte sie hier; in WSL gemessen (Pruefung-Govee-0.9.20, messe_h2.sh, Faelle
 * C1 bis C4): aus einem Archiv unter einem solchen Rest las die Bibliothek
 * dessen Konfiguration, schrieb dort aus der Zweitschrift eine govee.json und
 * lud dessen Sprachdatei.
 *
 * Der Name traegt kein Plugin-Kuerzel und ist deshalb abgesichert: zwei
 * Bibliotheken landen nie im selben Prozess, aber die Pruefung kostet nichts.
 */
if (!function_exists('lb_wurzel_ermitteln')) {
    function lb_wurzel_ermitteln()
    {
        $d = __DIR__;
        for ($i = 0; $i < 8; $i++) {
            if (is_dir($d . '/config/plugins') && is_dir($d . '/webfrontend')
                && is_file($d . '/config/system/general.json')) {
                return $d;
            }
            $eltern = dirname($d);
            if ($eltern === $d) { break; }
            $d = $eltern;
        }
        return '';
    }
}

/* Die Wurzel: $LBHOMEDIR, wenn dort config/plugins, data/plugins und config/system/general.json liegen,
 * sonst die Suche von hier aufwaerts (lb_wurzel_ermitteln, mit general.json).
 * Findet sie nichts, gibt es KEINE Wurzel. Bauart tb_lbhome() aus
 * Spotpreis-Tibber 0.9.19. */
function gv_lbhome()
{
    $h = getenv('LBHOMEDIR');
    if ($h && is_dir($h . '/config/plugins') && is_dir($h . '/data/plugins')
        && is_file($h . '/config/system/general.json')) {
        return rtrim($h, '/');
    }
    return lb_wurzel_ermitteln();
}

/** Der Rechnername aus HTTP_HOST fuer Adressen zum Abschreiben; eine IPv6-Adresse behaelt ihre Klammern. */
function gv_host($mit_port = true)
{
    $h = isset($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '';
    if (preg_match('/^(\[[0-9A-Fa-f:.]{2,45}\]|[A-Za-z0-9][A-Za-z0-9.\-]{0,252})(:[0-9]{1,5})?\z/', $h, $m)) {
        return $m[1] . ($mit_port && isset($m[2]) ? $m[2] : '');
    }
    return gethostname() ?: 'loxberry';
}

function gv_paths()
{
    static $p = null;
    if ($p !== null) {
        return $p;
    }
    $home = gv_lbhome();
    if ($home === '') {
        /* Ohne brauchbares LBHOMEDIR nur noch die Suche; findet sie nichts,
         * gibt es KEINE Wurzel (home leer, Archivmodus weiter unten).
         *
         * Bis 0.9.19 folgte hier der feste Pfad '/home/loxberry/loxberry', und
         * ein ungueltiges LBHOMEDIR blieb als Wurzel stehen. Unter diesem Pfad
         * liegt auf einem LoxBerry keine Wurzel (Regeln/06, Wurzel und ihr
         * Verweis) - der feste Pfad traf also nie die eigene Anlage, nur nichts
         * oder einen fremden Baum. In WSL gemessen (Pruefung-Govee-0.9.20, messe_h2.sh, Faelle B1
         * bis B5): aus einem ausgepackten Archiv ohne LBHOMEDIR las die
         * Bibliothek die Konfiguration eines Baums unter
         * /home/loxberry/loxberry und schrieb dort aus dessen Zweitschrift eine
         * govee.json. */
    }
    /* Der Pluginordner ergibt sich aus dem Ablageort dieser Datei. Der
     * MD5-Schluessel aus der plugindatabase.json wird bewusst NICHT benutzt -
     * er wird aus Autorenname, E-Mail und Plugin-Name gebildet und aendert
     * sich bei jedem Fork. */
    $dir = basename(dirname(__FILE__));
    /* Frueher wurde hier auf den festen Namen "govee" zurueckgefallen, sobald
     * config/plugins/<ordner> noch fehlte - etwa im Augenblick der
     * Installation. Haengt LoxBerry bei einer Zweitinstallation einen Zaehler
     * an (govee_01, weil der Name schon belegt war), zeigten deren Pfade damit
     * auf die ERSTE Installation: gemeinsame Konfiguration - und darin steht
     * der API-Schluessel -, gemeinsame Warteschlange, gemeinsames Protokoll.
     *
     * LBPPLUGINDIR ist die Auskunft von LoxBerry selbst und bleibt deshalb.
     * Der feste Name greift nur noch dort, wo der ermittelte nachweislich kein
     * Plugin-Ordner sein kann: aus dem ausgepackten Archiv heraus heisst er
     * "html". */
    /* Von LBPPLUGINDIR zaehlt nur der letzte Pfadteil, und die Namen, die
     * nachweislich kein Pluginordner sind, gelten auch dort nicht (Bauart
     * VolkswagenID 0.9.24, Spotpreis-Tibber 0.9.19). */
    $lbp = basename(rtrim((string) getenv('LBPPLUGINDIR'), '/'));
    $lbp_gilt = ($lbp !== '' && !in_array($lbp, array('.', '/', 'html', 'bin', 'plugins'), true));
    if ($lbp_gilt) {
        $dir = $lbp;
    } elseif ($dir === '' || $dir === '.' || $dir === '/'
              || $dir === 'html' || $dir === 'bin' || $dir === 'plugins') {
        $dir = 'govee';
    }
    /* Archivmodus. Die Pfade DER ANLAGE gelten nur, wenn diese Bibliothek dort
     * installiert liegt (<Wurzel>/webfrontend/html/plugins/<ordner>, physisch
     * verglichen) oder der Aufrufer Wurzel UND Ordner ausdruecklich nennt
     * ($LBHOMEDIR und $LBPPLUGINDIR - so arbeiten die Pruefwerkzeuge mit ihrer
     * Attrappe, und so verwaltet bin/dienst.sh aus einem Archiv heraus die
     * Anlage). Sonst ist das ein ausgepacktes Archiv oder ein Pruefordner:
     * alles bleibt in dessen eigenem Ordner, und bin/govee_dienst.php steigt
     * aus (gv_keine_wurzel_abbruch()).
     *
     * Bis 0.9.20 nahm ein Archiv unterhalb einer echten Wurzel diese Wurzel
     * und den festen Namen 'govee' - Konfiguration, Warteschlange, Daten und
     * Protokoll der Anlage; mit $LBHOMEDIR allein, wie es am Geraet in
     * /etc/environment steht, ebenso (in WSL gemessen, Pruefung-Govee-0.9.21,
     * Faelle B1, B2, B6, B7). Bauart wie tb_paths() in Spotpreis-Tibber
     * 0.9.19. */
    $gefunden = $home;
    if ($home !== '') {
        $soll = @realpath($home . '/webfrontend/html/plugins/' . basename(__DIR__));
        $ist = @realpath(__DIR__);
        $installiert = ($soll !== false && $ist !== false && $soll === $ist);
        $ausdruecklich = $lbp_gilt && $home === rtrim((string) getenv('LBHOMEDIR'), '/');
        if (!$installiert && !$ausdruecklich) {
            $home = '';
        }
    }
    if ($home !== '') {
        $p = array(
            'home'      => $home,
            'archiv'    => '',
            'plugin'    => $dir,
            'configdir' => $home . '/config/plugins/' . $dir,
            'config'    => $home . '/config/plugins/' . $dir . '/govee.json',
            'geheim'    => $home . '/config/plugins/' . $dir . '/geheim.json',
            /* 0.9.42: Zweitschrift des Cloud-Schluessels neben dem Konfigordner - derselbe Name, unter dem
             * preupgrade.sh sie seit 0.9.9 ablegt und postinstall.sh sie wiederfindet. */
            'geheim_sicherung' => $home . '/config/plugins/' . $dir . '.backup.geheim.json',
            'sicherung' => $home . '/config/plugins/' . $dir . '.backup.json',
            'datadir'   => $home . '/data/plugins/' . $dir,
            'bindir'    => $home . '/bin/plugins/' . $dir,
            'logdir'    => $home . '/log/plugins/' . $dir,
            'log'       => $home . '/log/plugins/' . $dir . '/govee.log',
        );
    } else {
        $basis = dirname(dirname(__DIR__));
        $p = array(
            'home'      => '',
            /* Die gefundene Wurzel, wenn diese Datei NICHT darin installiert
             * liegt (Archivmodus) - fuer die Meldung; sonst leer. */
            'archiv'    => $gefunden,
            'plugin'    => $dir,
            'configdir' => $basis . '/config',
            'config'    => $basis . '/config/govee.json',
            'geheim'    => $basis . '/config/geheim.json',
            'geheim_sicherung' => $basis . '/config/geheim.backup.json',
            'sicherung' => $basis . '/config/govee.backup.json',
            'datadir'   => $basis . '/data',
            'bindir'    => $basis . '/bin',
            'logdir'    => $basis . '/log',
            'log'       => $basis . '/log/govee.log',
        );
    }
    return $p;
}

/* Fuer bin/govee_dienst.php: ohne Wurzel, oder aus einem ausgepackten
 * Archiv heraus, nichts tun - eine Fehlermeldung auf stderr, Rueckgabewert 1.
 * Der Aufruf steht dort VOR allem, was schreibt oder einen Port bindet.
 * Bauart tb_keine_wurzel_abbruch() aus Spotpreis-Tibber 0.9.19. */
function gv_keine_wurzel_abbruch($programm)
{
    $p = gv_paths();
    if ($p['home'] !== '') {
        return;
    }
    if ($p['archiv'] !== '') {
        fwrite(STDERR, $programm . ': Diese Datei liegt nicht in der Installation unter '
            . $p['archiv'] . "\n"
            . '(ausgepacktes Archiv oder Pruefordner). Damit nichts in die Anlage kommt,' . "\n"
            . 'wurde nichts abgefragt, nichts gesendet und nichts geschrieben.' . "\n"
            . 'Abhilfe: das Programm aus ' . $p['archiv'] . '/bin/plugins/<ordner> aufrufen' . "\n"
            . 'oder LBHOMEDIR und LBPPLUGINDIR ausdruecklich setzen.' . "\n");
        exit(1);
    }
    fwrite(STDERR, $programm . ': Es wurde kein LoxBerry-Wurzelverzeichnis gefunden.' . "\n"
        . '$LBHOMEDIR ist nicht gesetzt, und oberhalb von ' . __DIR__ . ' traegt kein' . "\n"
        . 'Verzeichnis config/plugins, webfrontend und config/system/general.json.' . "\n"
        . 'Es wurde nichts abgefragt, nichts gesendet und nichts geschrieben.' . "\n");
    exit(1);
}

/* ==================================================================
 * Konfiguration
 * ================================================================== */

function gv_vorgaben()
{
    return gv_ansage_vorgaben() + array(
        'geraete'       => array(),
        'intervall'     => 30,     // Sekunden zwischen zwei Statusabfragen
        'suchtakt'      => 0,      // Minuten; 0 = nur auf Knopfdruck suchen
        'mqtt_ein'      => 1,
        'mqtt_topic'    => 'govee',
        'steuerung_ein' => 0,
        'cloud_ein'     => 0,
        'cloud_takt'    => 5,      // Minuten; die Cloud hat eine Anfragegrenze
        'aktionstoken'  => '',
        'wartezeit'     => 6,
        'pt_frei'       => 0,      // rohe ptReal-Befehle ueber den Endpunkt?
        'szenen'        => array(), // selbst hinterlegte Szenen
        'mitschnitt_bis' => 0,     // Unixzeit; 0 = aus. Laeuft von selbst ab.
        /* Die hoechste je vergebene Geraetenummer. Das Formular schreibt sie
         * seit 0.9.9; ohne Eintrag hier wies das Zurueckspielen die EIGENE
         * Sicherung als "unbekannte Einstellung" ab (U3). */
        'nr_hoechste'   => 0,
        /* Gruppe 3 / MQTT (0.9.30): Haken "Befehle ueber MQTT annehmen" der Befehlsbruecke, ab Werk aus.
         * Schaltende Befehle brauchen zusaetzlich steuerung_ein (zweiter Haken, Entwurf gv E7). */
        'befehle_mqtt_ein' => 0,
        /* 0.9.40: Haken "Farbe aus einer Lichtsteuerung annehmen" (Befehl loxfarbe, HTTP und MQTT), ab Werk aus.
         * Gilt zusaetzlich zu steuerung_ein und, auf dem MQTT-Weg, zu befehle_mqtt_ein. */
        'loxfarbe_ein' => 0,
        'schaubild' => schaubild_vorgaben(),
    );
}

function gv_json_lesen($pfad)
{
    if (!is_file($pfad)) {
        return array();
    }
    $d = json_decode((string) @file_get_contents($pfad), true);
    return is_array($d) ? $d : array();
}

/**
 * Erst in eine Nebendatei, dann umbenennen - so liest niemand eine halb
 * geschriebene Datei. Die Rechte gehoeren an das ANLEGEN, nicht hinterher:
 * "schreiben, dann chmod" laesst die Datei fuer die Dauer des Schreibens mit
 * den Vorgaben der umask stehen. Die Nebendatei traegt die PID im Namen,
 * sonst zerlegen zwei gleichzeitige Schreiber einander die Datei.
 */
function gv_json_schreiben($pfad, $daten, $rechte = null)
{
    $json = json_encode($daten, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return $json !== false && gv_datei_schreiben($pfad, $json, $rechte);
}

function gv_datei_schreiben($pfad, $json, $rechte = null)
{
    $ordner = dirname($pfad);
    if (!is_dir($ordner) && !@mkdir($ordner, 0775, true) && !is_dir($ordner)) {
        return false;
    }
    $tmp = $pfad . '.tmp.' . getmypid();
    $fh = @fopen($tmp, 'c');
    if ($fh === false) {
        return false;
    }
    if ($rechte !== null) {
        @chmod($tmp, $rechte);
    }
    /* Erfolg heisst: jedes Byte geschrieben, geleert, geschlossen und
     * zurueckgelesen (C1, Durchgang 29.09.2026). Bis 0.9.22 galt
     * "fwrite() !== false": bei voller Karte schrieb PHP 1024 von 1874 Byte,
     * die Funktion meldete Erfolg, und die gekuerzte Datei ersetzte
     * Konfiguration und Zweitschrift (in WSL gemessen, govee_agenten/code,
     * Befund 1). */
    $ok = ftruncate($fh, 0) && @fwrite($fh, $json) === strlen($json);
    $ok = @fflush($fh) && $ok;
    $ok = @fclose($fh) && $ok;
    if ($ok) {
        clearstatcache(true, $tmp);
        $ok = ((string) @file_get_contents($tmp) === $json);
    }
    if (!$ok) {
        @unlink($tmp);
        return false;
    }
    if (!@rename($tmp, $pfad)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

/**
 * Wie stand die Konfiguration beim letzten Lesen da?
 *
 *   ok            gelesen, gueltig
 *   leer          nicht vorhanden oder {} - der Zustand nach der Installation
 *   zweitschrift  aus der Sicherung geholt
 *   kaputt        vorhanden, aber kein gueltiges JSON
 *
 * Die Lage wird gebraucht, weil sie darueber entscheidet, ob die Zweitschrift
 * angefasst werden darf.
 */
function gv_config_lage($setzen = null)
{
    static $lage = 'ok';
    if ($setzen !== null) {
        $lage = $setzen;
    }
    return $lage;
}

/**
 * Die Konfiguration lesen.
 *
 * $heilen = false liest nur. Das ist die Betriebsart des unangemeldeten
 * Endpunkts: wer sich nicht ausweisen kann, legt nichts an und schreibt
 * nichts - auch nichts Harmloses. Gemessen am 20.08.2026: ein einziger Aufruf
 * OHNE Token, korrekt mit 403 beantwortet, hat die Konfiguration aus der
 * Sicherung zurueckgeschrieben.
 *
 * Ungueltiges JSON ist ein FEHLER, kein leerer Wert. Vorher wurde daraus
 * stillschweigend array(), daraus per array_merge die Werkseinstellung, und
 * weil damit das Token fehlte, erzeugte gv_token() ein neues und schrieb es
 * samt Zweitschrift zurueck. Gemessen: Geraete weg, alle Loxone-Adressen
 * ungueltig, Sicherung vernichtet, kein Wort im Protokoll.
 */
function gv_config($heilen = true)
{
    $p = gv_paths();
    $roh = is_file($p['config']) ? trim((string) @file_get_contents($p['config'])) : '';
    $daten = null;
    $lage = 'ok';

    if ($roh !== '') {
        $daten = json_decode($roh, true);
        if (!is_array($daten)) {
            $lage = 'kaputt';
            $daten = null;
            if ($heilen) {
                /* Die beschaedigte Datei bleibt als .kaputt liegen - sie ist
                 * das einzige Stueck Beweis, wenn jemand hinterher fragt, was
                 * verloren ging. Und sie wird aus dem Weg geraeumt, damit der
                 * naechste Aufruf nicht wieder ueber sie stolpert. */
                @rename($p['config'], $p['config'] . '.kaputt');
                gv_log_gebremst('cfg_kaputt', 'Die Konfiguration war kein gueltiges JSON. '
                    . 'Sie liegt jetzt als ' . basename($p['config']) . '.kaputt daneben; '
                    . 'weitergearbeitet wird mit der Zweitschrift.');
            }
        } elseif (!$daten) {
            $lage = 'leer';
            $daten = null;
        }
    } else {
        $lage = 'leer';
    }

    if ($daten === null) {
        /* Die Zweitschrift wird GELESEN, nicht kopiert. Erst wenn das Lesen
         * gelungen ist, wird sie - und nur wo Schreiben erlaubt ist - wieder
         * als Konfiguration hingelegt. */
        $z = gv_json_lesen($p['sicherung']);
        if ($z) {
            $daten = $z;
            $lage = 'zweitschrift';
            if ($heilen) {
                @mkdir($p['configdir'], 0775, true);
                gv_json_schreiben($p['config'], $z, 0600);
                gv_log_gebremst('cfg_geheilt',
                    'Die Konfiguration wurde aus der Zweitschrift wiederhergestellt.');
            }
        }
    }

    gv_config_lage($lage);
    return gv_config_grenzen(array_merge(gv_vorgaben(), is_array($daten) ? $daten : array()));
}

/** Zahlen, Schalter und Geraetewerte in die Grenzen von gv_regeln() bringen; gemeldet wird es ueber gv_lade_beanstandungen(). */
function gv_config_grenzen(array $cfg)
{
    $vorgaben = gv_vorgaben();
    $r = gv_regeln();
    foreach ($r['zahlen'] as $k => $g) {
        $cfg[$k] = is_numeric($cfg[$k]) ? max($g[0], min($g[1], (int) $cfg[$k])) : $vorgaben[$k];
    }
    foreach ($r['schalter'] as $k) {
        $cfg[$k] = empty($cfg[$k]) ? 0 : 1;
    }
    if (!is_array($cfg['geraete'])) {
        $cfg['geraete'] = array();
    }
    foreach ($cfg['geraete'] as $i => $z) {
        if (!is_array($z)) {
            continue;
        }
        foreach ($r['zeile'] as $k => $g) {
            if (isset($z[$k]) && $z[$k] !== '') {
                $cfg['geraete'][$i][$k] = is_numeric($z[$k]) ? max($g[0], min($g[1], (int) $z[$k])) : $r['zeile_vorgabe'][$k];
            }
        }
    }
    return $cfg;
}

/* Lade-Beanstandungen (Regeln/05, gemeinsames Sicherungsmodul): was beim Laden nicht so gilt, wie es gespeichert ist,
 * steht gelb im Reiter Einstellungen, rot im Reiter Test und einmal im Protokoll; die Datei bleibt unveraendert. */

/** Die rohen Werte der Konfigurationsdatei, null = keine lesbare Datei. Schreibt nichts. */
function gv_lade_roh()
{
    $p = gv_paths();
    clearstatcache(true, $p['config']);
    $roh = is_file($p['config']) ? trim((string) @file_get_contents($p['config'])) : '';
    $d = ($roh !== '' && $roh[0] === '{') ? json_decode($roh, true) : null;
    return is_array($d) ? $d : null;
}

/** Die Beschreibung dazu; geheim sind die Sprechtoken (aktionstoken und cloud_key immer). */
function gv_lade_b($maskiert = true)
{
    $b = gv_sicherung_beschreibung();
    $b['geheim'] = array_map(function ($n) { return 'tts.' . $n; }, ansage_geheim());
    $b['e'] = $maskiert ? 'gv_e' : function ($s) { return (string) $s; };
    return $b;
}

/** Der verwendete Stand: die Konfiguration mit dem Sprach- und dem Meldeblock, wie sie im Betrieb gelten. */
function gv_lade_verwendet($cfg = null)
{
    if (!is_array($cfg)) { $cfg = gv_config(false); }
    if (array_key_exists('tts', $cfg)) { $cfg['tts'] = gv_tts($cfg); }
    if (array_key_exists('meldung', $cfg)) { $cfg['meldung'] = gv_meld_block($cfg); }
    return $cfg;
}

function gv_lade_beanstandungen($cfg = null, $maskiert = true)
{
    $d = gv_lade_roh();
    if ($d === null) { return array(); }
    return sicherung_lade_beanstandungen(gv_lade_b($maskiert), $d, gv_lade_verwendet($cfg));
}

/** Vor dem Schreiben: jedes beanstandete Feld, das $cfg nicht geaendert hat, bekommt seinen Dateiwert zurueck. */
function gv_lade_behalten(array $cfg)
{
    $d = gv_lade_roh();
    if ($d === null) { return $cfg; }
    $v = gv_lade_verwendet();
    list($cfg, ) = sicherung_lade_behalten($cfg, $d, $v, sicherung_lade_beanstandungen(gv_lade_b(false), $d, $v));
    return $cfg;
}

/** Knopf "Angezeigte Werte uebernehmen": array(uebernommene Namen, Namen ohne gueltigen Ersatzwert, geschrieben). */
function gv_lade_uebernehmen()
{
    $d = gv_lade_roh();
    if ($d === null) { return array(array(), array(), true); }
    $v = gv_lade_verwendet();
    $b = gv_lade_b(false);
    list($neu, $namen) = sicherung_lade_uebernehmen_stand($d, $v, sicherung_lade_beanstandungen($b, $d, $v));
    $offen = array();
    foreach (sicherung_lade_beanstandungen($b, $neu, $v) as $x) { $offen[] = (string) $x['feld']; }
    $namen = array_values(array_diff($namen, $offen));
    return array($namen, $offen, $namen ? gv_config_speichern($neu, false) : true);
}

/** Einmal je Aenderung ins Protokoll (nur Namen und Gruende, nie Werte). */
function gv_lade_melden(array $beanst)
{
    $d = gv_paths()['datadir'];
    if ($d === '' || !is_dir($d)) { return; }
    if (sicherung_lade_melden_faellig($beanst, $d . '/lade_beanstandungen.merk')) {
        gv_log(sicherung_lade_protokollzeile($beanst));
    }
}

/** Dienst: fehlende Einstellungen eintragen, dann die Lade-Beanstandungen einmal melden. */
function gv_dienst_pflege()
{
    $r = gv_config_vervollstaendigen();
    if ($r['stand'] !== 'ruht') { gv_lade_melden(gv_lade_beanstandungen()); }
    return $r;
}

/** $lade_behalten = false beim Zurueckspielen, beim Vervollstaendigen und beim Uebernehmen der angezeigten Werte. */
function gv_config_speichern($cfg, $lade_behalten = true)
{
    $p = gv_paths();
    if ($lade_behalten && is_array($cfg)) { $cfg = gv_lade_behalten($cfg); }
    if (!gv_json_schreiben($p['config'], $cfg, 0600)) {
        return false;
    }
    /* Die Zweitschrift wird NICHT aufgefrischt, solange die Lage unklar ist.
     * Sonst schreibt ein Stand, der aus der Werkseinstellung entstanden ist,
     * die letzte heile Sicherung tot - genau die Kette, die oben steht. */
    if (gv_config_lage() === 'kaputt') {
        return true;
    }
    /* Die Zweitschrift mit demselben Helfer - Rechte 0600 am Anlegen,
     * Rueckgabewert geprueft, zurueckgelesen - und erst NACH der gelungenen
     * Konfiguration (C1). Bis 0.9.22 kopierte copy() die Datei ungeprueft;
     * eine gekuerzte Konfiguration ueberschrieb so auch die Zweitschrift. */
    if (!gv_json_schreiben($p['sicherung'], $cfg, 0600)) {
        gv_log_gebremst('zweitschrift', 'Die Zweitschrift ' . $p['sicherung']
            . ' liess sich nicht schreiben; die Konfiguration selbst ist gespeichert.');
    }
    return true;
}

/** Leere Objekte des Rohtextes ($o, json_decode ohne true) im Feld $a wieder als Objekt fuehren (11.11.2026),
 *  damit json_encode() sie als {} und nicht als [] schreibt - oben wie verschachtelt, auch unter fremden
 *  Schluesseln. Nur fuer gv_config_vervollstaendigen(); das Speichern im Formular bleibt, wie es ist.
 *  Bauart Bewaesserung 0.9.56 (bw_json_leere_objekte()). */
function gv_json_leere_objekte($a, $o)
{
    if (!is_array($a)) { return $a; }
    if (is_object($o)) {
        if (!get_object_vars($o) && $a === array()) { return new stdClass(); }
        foreach ($a as $k => $v) {
            $ks = (string) $k;
            if (is_array($v) && property_exists($o, $ks)) { $a[$k] = gv_json_leere_objekte($v, $o->$ks); }
        }
    } elseif (is_array($o)) {
        foreach ($a as $k => $v) {
            if (is_array($v) && array_key_exists($k, $o)) { $a[$k] = gv_json_leere_objekte($v, $o[$k]); }
        }
    }
    return $a;
}

/**
 * Konfiguration vervollstaendigen (seit 0.9.37, Regeln/05 "Die Konfiguration
 * wird vervollstaendigt, nicht nur ergaenzt"; Bauform Docker NG 1.3.7).
 *
 * Bis 0.9.36 ergaenzte gv_config() fehlende Schluessel bei jedem Lesen nur
 * im Speicher; in govee.json kamen sie erst mit dem naechsten Speichern im
 * Formular. Aufgerufen vom Dienst (bin/govee_dienst.php) vor dem Lesen der
 * Konfiguration seiner Runde - einmal nach dem Start, und solange die Marke
 * der Aktualisierung liegt, in jeder Runde erneut, bis sie gefallen ist:
 * postupgrade.sh startet den Dienst, bevor es die Marke wegraeumt.
 *
 * - Nur mit LoxBerry-Wurzel (kein Archivmodus), nicht waehrend einer
 *   Aktualisierung (gv_upgrade_marke(), dieselben Grenzen wie dienst.sh).
 * - Nur, wenn govee.json lesbar ist, ein Objekt ist und ein gueltiges, nicht
 *   leeres Aktionstoken traegt (gv_token_da(), dasselbe Merkmal, das
 *   der Endpunkt verlangt). Eine fehlende, leere ("{}") oder kaputte Datei
 *   ist Sache der Selbstheilung in gv_config().
 * - Geschrieben werden die WERTE AUS DER DATEI plus die fehlenden Vorgaben;
 *   fremde Schluessel bleiben stehen. Fehlende Schluessel bekommen den Wert,
 *   den gv_config() fuer sie liest - das ist hier die Vorgabe, denn
 *   gv_config() kennt keine Lese-Regel fuer Bestandsdateien. Die Uebernahme
 *   einer ansage.json (gv_ansage_cfg(), Vermerk ansage_aus_datei) bleibt
 *   davon unberuehrt: der nachgetragene Vermerk ist die Vorgabe 0.
 * - Nur die Schluessel der Vorgaben (die schreibt auch das Speichern), nur
 *   oberste Ebene, nur wenn einer fehlt - damit bleibt es bei einem
 *   Schreibvorgang.
 * - Geschrieben wird ueber gv_config_speichern() (0600, Zweitschrift wie
 *   beim Speichern). Genau eine Protokollzeile mit den Namen, nie Werte.
 *
 * Rueckgabe: array('stand' => ohne_wurzel|ruht|ohne_datei|ohne_merkwort
 *                  |vollstaendig|ergaenzt|fehler, 'schluessel' => array(...))
 */
function gv_config_vervollstaendigen()
{
    $p = gv_paths();
    if ($p['home'] === '') {
        return array('stand' => 'ohne_wurzel', 'schluessel' => array());
    }
    list(, $gv_marke_gilt) = gv_upgrade_marke();
    if ($gv_marke_gilt) {
        return array('stand' => 'ruht', 'schluessel' => array());
    }
    clearstatcache(true, $p['config']);
    if (!is_file($p['config'])) {
        return array('stand' => 'ohne_datei', 'schluessel' => array());
    }
    $roh = @file_get_contents($p['config']);
    $datei = is_string($roh) ? json_decode($roh, true) : null;
    if (!is_array($datei) || !array_key_exists('aktionstoken', $datei)
        || !gv_token_da($datei['aktionstoken'])) {
        return array('stand' => 'ohne_merkwort', 'schluessel' => array());
    }
    // Ein leeres Objekt der Datei ({}) bliebe nach json_decode(..., true) ein leeres Feld und kaeme beim
    // Schreiben als [] zurueck - der Rohwert wird erhalten, bevor ergaenzt wird (11.11.2026).
    $datei = gv_json_leere_objekte($datei, json_decode($roh));
    $fehlend = array();
    foreach (gv_vorgaben() as $k => $w) {
        if (!array_key_exists($k, $datei)) {
            $datei[$k] = $w;
            $fehlend[] = $k;
        }
    }
    if (!$fehlend) {
        return array('stand' => 'vollstaendig', 'schluessel' => array());
    }
    if (!gv_config_speichern($datei, false)) {
        gv_log('Konfiguration NICHT vervollstaendigt: govee.json liess sich nicht schreiben ('
            . count($fehlend) . ' fehlende Schluessel).');
        return array('stand' => 'fehler', 'schluessel' => $fehlend);
    }
    gv_log('Konfiguration vervollstaendigt - ' . count($fehlend)
        . ' fehlende Vorgaben in govee.json geschrieben: ' . implode(', ', $fehlend));
    return array('stand' => 'ergaenzt', 'schluessel' => $fehlend);
}

/**
 * Der Cloud-Schluessel steht in einer EIGENEN Datei mit Rechten 0600 - nicht
 * in der Konfiguration, die die Oberflaeche anzeigt (Hausregel).
 */
function gv_geheim()
{
    $zweit = gv_geheim_holbar();
    return array_merge(array('cloud_key' => ''), $zweit === null ? gv_json_lesen(gv_paths()['geheim']) : json_decode($zweit, true));
}

/** Inhalt der Zweitschrift, wenn geheim.json fehlt, leer oder beschaedigt ist, sonst null. Ein geleerter Schluessel ist Absicht. */
function gv_geheim_holbar()
{
    $p = gv_paths();
    clearstatcache();
    if (is_file($p['geheim'])) {
        $roh = @file_get_contents($p['geheim']);
        $d = json_decode((string) $roh, true);
        if ($roh === false || (is_array($d) && array_key_exists('cloud_key', $d))) {
            return null;
        }
    }
    $zweit = is_file($p['geheim_sicherung']) ? (string) @file_get_contents($p['geheim_sicherung']) : '';
    $z = json_decode($zweit, true);
    return is_array($z) && isset($z['cloud_key']) && is_string($z['cloud_key']) && trim($z['cloud_key']) !== '' ? $zweit : null;
}

/** Nur fuer die angemeldete Seite: geheim.json Byte fuer Byte aus der Zweitschrift zurueckholen. */
function gv_geheim_heilen()
{
    $zweit = gv_geheim_holbar();
    if ($zweit === null || gv_upgrade_marke()[1] === 1) {
        return;
    }
    $f = gv_paths()['geheim'];
    $alt = is_file($f) ? trim((string) @file_get_contents($f), " \t\r\n") : '';
    $daneben = '';
    if (!in_array($alt, array('', '{}', '[]'), true)) {
        if (!@rename($f, $f . '.kaputt')) {
            return;
        }
        @chmod($f . '.kaputt', 0600);
        $daneben = ' Die beschaedigte Datei liegt als ' . basename($f) . '.kaputt daneben.';
    }
    if (gv_datei_schreiben($f, $zweit, 0600)) {
        gv_log('Der Cloud-Schluessel (' . basename($f) . ') wurde aus der Zweitschrift wiederhergestellt.' . $daneben);
    } else {
        gv_log_gebremst('geheim_heilen', 'Der Cloud-Schluessel (' . basename($f) . ') liess sich nicht aus der Zweitschrift wiederherstellen.' . $daneben);
    }
}

/* 0.9.42: Wer geheim.json schreibt, zieht die Zweitschrift neben dem Konfigordner mit (Regeln/05, Zweitschrift und
 * Selbstheilung; Mindeststandard Welle 1 Nr. 4). Bis 0.9.41 entstand sie nur in preupgrade.sh: ein Schluessel, der
 * nach dem letzten Update eingetragen oder geloescht wurde, stand bis zum naechsten Update anders in der Zweitschrift.
 * Erst die Datei, dann die Zweitschrift, beide 0600 am Anlegen und zurueckgelesen (gv_json_schreiben()).
 * Misslingt nur die Zweitschrift, ist der Schluessel gespeichert; das Protokoll sagt es, und das Zurueckspielen
 * einer Sicherung meldet es (Paar geheim.json im Rueckruf 'zweitschrift'). */
function gv_geheim_speichern($g)
{
    $p = gv_paths();
    if (!gv_json_schreiben($p['geheim'], $g, 0600)) {
        return false;
    }
    if (!gv_json_schreiben($p['geheim_sicherung'], $g, 0600)) {
        if (trim((string) $g['cloud_key']) === '' && !@unlink($p['geheim_sicherung'])) {
            @file_put_contents($p['geheim_sicherung'], '');     // ein geloeschter Schluessel darf dort nicht stehen bleiben
        }
        gv_log_gebremst('zweitschrift_geheim', 'Die Zweitschrift ' . $p['geheim_sicherung']
            . ' liess sich nicht schreiben; der Cloud-Schluessel selbst ist gespeichert.');
    }
    return true;
}

/**
 * Geraeteliste, 1-basiert, nur vollstaendige Eintraege.
 *
 *   art=lan    braucht ip
 *   art=cloud  braucht sku und device (die Geraetekennung aus der Cloud)
 *
 * pixel  = Anzahl der einzeln ansprechbaren Pixel im Graffiti-Betrieb.
 *          Bei der H6076-Stehlampe sind das 14 Gruppen zu je 6 LEDs.
 *          0 heisst: das Geraet kann keine Segmente, die Balkenanzeige und
 *          die Segmentbefehle werden dann abgewiesen statt ins Leere gesendet.
 */
function gv_geraete($cfg = null)
{
    /* $cfg: fuer den Endpunkt, der nur ungeheilt liest (gv_config(false));
     * ohne Angabe wie bisher. */
    if (!is_array($cfg)) {
        $cfg = gv_config();
    }
    $out = array();
    $n = 0;
    foreach ((array) $cfg['geraete'] as $g) {
        if (!is_array($g)) {
            continue;
        }
        $art = (isset($g['art']) && $g['art'] === 'cloud') ? 'cloud' : 'lan';
        $ip = trim((string) (isset($g['ip']) ? $g['ip'] : ''));
        $sku = trim((string) (isset($g['sku']) ? $g['sku'] : ''));
        $device = trim((string) (isset($g['device']) ? $g['device'] : ''));
        if ($art === 'lan' && $ip === '') {
            continue;
        }
        if ($art === 'cloud' && ($sku === '' || $device === '')) {
            continue;
        }
        $n++;
        /* Die Nummer ist eine ADRESSE, keine Aufzaehlung. Sie steht in der
         * Konfiguration; fehlt sie (jede Anlage vor 0.9.9), wird die
         * bisherige Zaehlung genommen - dann bleibt alles, wie es war, bis
         * einmal gespeichert wird. Danach wandert eine Nummer nie mehr. */
        $nr = (isset($g['nr']) && (int) $g['nr'] > 0 && !isset($out[(int) $g['nr']]))
            ? (int) $g['nr'] : 0;
        if ($nr === 0) {
            $nr = $n;
            while (isset($out[$nr])) {
                $nr++;
            }
        }
        $out[$nr] = array(
            'nr'     => $nr,
            'name'   => trim((string) (isset($g['name']) ? $g['name'] : '')) !== ''
                        ? trim((string) $g['name']) : ('Govee ' . $nr),
            'art'    => $art,
            'ip'     => $ip,
            'sku'    => $sku,
            'device' => $device,
            'pixel'  => isset($g['pixel']) && $g['pixel'] !== '' ? (int) $g['pixel'] : 0,
            'kmin'   => isset($g['kmin']) && $g['kmin'] !== '' ? (int) $g['kmin'] : 2700,
            'kmax'   => isset($g['kmax']) && $g['kmax'] !== '' ? (int) $g['kmax'] : 6500,
            /* Manche Leuchten gehen nicht mit 'turn' an - das steht seit jeher
             * unter den bekannten Grenzen im README. Fuer sie gibt es den
             * ptReal-Weg (33 01 xx und 33 04 xx), und der lag bis 0.9.8
             * fertig und geprueft im Code, ohne dass ihn irgendetwas aufrief. */
            'pt'     => (isset($g['pt']) && (int) $g['pt'] === 1) ? 1 : 0,
        );
    }
    ksort($out);
    return $out;
}

function gv_geraet($nr)
{
    /* Keine Rundung: 0 (oder weniger) ist kein Geraet und wird abgewiesen
     * wie jede unbekannte Nummer (C5). Bis 0.9.22 machte max(1, ...) aus
     * geraet=0 die Leuchte 1, und der Endpunkt schaltete sie still
     * (govee_agenten/code, Befund 5). */
    $nr = (int) $nr;
    if ($nr < 1) {
        return null;
    }
    $g = gv_geraete();
    return isset($g[$nr]) ? $g[$nr] : null;
}

/**
 * Die naechste freie Geraetenummer. Vergebene Nummern werden nie wieder
 * ausgegeben, auch nicht nach dem Entfernen des Geraets - sonst zeigte ein
 * bestehender virtueller Eingang auf eine andere Leuchte.
 */
function gv_naechste_nummer($cfg)
{
    $hoechste = 0;
    foreach ((array) (isset($cfg['geraete']) ? $cfg['geraete'] : array()) as $g) {
        if (is_array($g) && isset($g['nr'])) {
            $hoechste = max($hoechste, (int) $g['nr']);
        }
    }
    if (isset($cfg['nr_hoechste'])) {
        $hoechste = max($hoechste, (int) $cfg['nr_hoechste']);
    }
    return $hoechste + 1;
}

/**
 * Die letzte Stoerung quittieren.
 *
 * Sie bleibt sonst stehen, bis jemand sie liest - das ist Absicht: der
 * Waechter startet den Dienst binnen einer Minute neu, und bis 0.9.8 loeschte
 * der erste geglueckte Durchlauf die Ursache, bevor jemand hinsehen konnte.
 */
function gv_stoerung_quittieren()
{
    $z = gv_zustand();
    $z['fehler'] = '';
    $z['fehler_ts'] = 0;
    return gv_abbild_datei('zustand', $z);
}

/* Zufallstoken fuer den unangemeldeten Endpunkt. Zeichenvorrat und Laenge
 * stehen an EINER Stelle; gv_token_gueltig() prueft gegen genau diese (U4). */
define('GV_TOKEN_ZEICHEN', 'abcdefghijkmnpqrstuvwxyz23456789');
define('GV_TOKEN_LAENGE', 24);

function gv_token_erzeugen($laenge = GV_TOKEN_LAENGE)
{
    $zeichen = GV_TOKEN_ZEICHEN;
    $t = '';
    for ($i = 0; $i < $laenge; $i++) {
        $t .= $zeichen[random_int(0, strlen($zeichen) - 1)];
    }
    return $t;
}

/**
 * Hat ein Token die Form, die gv_token_erzeugen() erzeugt? (U4)
 * \z statt $: ein angehaengter Zeilenumbruch ist kein Token.
 */
function gv_token_gueltig($t)
{
    return is_string($t)
        && preg_match('/^[' . GV_TOKEN_ZEICHEN . ']{' . GV_TOKEN_LAENGE . '}\z/', $t) === 1;
}

/** Ein gespeichertes Token anderer Form gilt weiter und wird gemeldet (Regeln/05); "Array" ist der Rest einer Liste, kein Token. */
function gv_token_da($t)
{
    return is_string($t) && trim($t) !== '' && $t !== 'Array';
}

function gv_token()
{
    $cfg = gv_config();
    if (trim((string) $cfg['aktionstoken']) === '') {
        $cfg['aktionstoken'] = gv_token_erzeugen();
        gv_config_speichern($cfg);
    }
    return (string) $cfg['aktionstoken'];
}

/**
 * Das Merkmal, das jedes Formular der Oberflaeche mitschickt.
 *
 * Abgeleitet aus dem Aktionstoken, das ohnehin geheim ist und die Anlage nie
 * verlaesst. Fehlt es, gibt es nichts zu vergleichen - dann liefert diese
 * Funktion einen Leerstring, und die Pruefung weist ab. hash_equals('', '')
 * waere sonst wahr, und der Schutz fiele offen aus.
 */
function gv_formtoken($cfg = null)
{
    if ($cfg === null) {
        $cfg = gv_config();
    }
    $t = trim((string) (isset($cfg['aktionstoken']) ? $cfg['aktionstoken'] : ''));
    return $t === '' ? '' : hash_hmac('sha256', 'formular-v1', $t);
}

/* ==================================================================
 * Zwischenspeicher
 * ================================================================== */

/** loxone.json oder zustand.json lesen, mit $daten schreiben; laesst sich der Datenordner nicht beschreiben, im Zwischenordner. */
function gv_abbild_datei($name, $daten = null)
{
    $f = gv_paths()['datadir'] . '/' . $name . '.json';
    if ($daten !== null) {
        $json = json_encode($daten, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $json !== false && meld_merker_schreiben($f, $json) !== '';
    }
    $d = json_decode(meld_merker_lesen($f), true);
    return is_array($d) ? $d : array();
}

function gv_loxone()
{
    return gv_abbild_datei('loxone');
}

function gv_zustand()
{
    return gv_abbild_datei('zustand');
}

/**
 * Die zuletzt abgeholte Cloud-Geraeteliste, aufbereitet.
 *
 * Bis 0.9.8 schrieb der Dienst cloud.json und niemand las sie - dabei stehen
 * genau darin SKU und Geraetekennung, die man zum Eintragen von Hand braucht.
 *
 * Rueckgabe: array(Liste, Zeitstempel)
 */
function gv_cloud_liste()
{
    $c = gv_json_lesen(gv_paths()['datadir'] . '/cloud.json');
    $roh = isset($c['antwort']['data']) && is_array($c['antwort']['data'])
        ? $c['antwort']['data'] : array();
    $liste = array();
    foreach ($roh as $g) {
        if (!is_array($g) || !isset($g['device'])) {
            continue;
        }
        $liste[] = array(
            'sku'    => isset($g['sku']) ? (string) $g['sku'] : '',
            'device' => (string) $g['device'],
            'name'   => isset($g['deviceName']) ? (string) $g['deviceName'] : '',
        );
    }
    return array($liste, isset($c['ts']) ? (int) $c['ts'] : 0);
}

function gv_gefunden()
{
    return gv_json_lesen(gv_paths()['datadir'] . '/gefunden.json');
}

/**
 * Grenze, ab der ein Wert als veraltet gilt.
 *
 * Deutlich ueber dem Abruftakt, damit ein einzelner verpasster Durchlauf noch
 * keine Ausfallmeldung ausloest - dieselbe Ueberlegung wie fuer die Schwelle
 * im Loxone-Baustein.
 */
function gv_altersgrenze($cfg = null, $art = 'lan')
{
    if ($cfg === null) {
        $cfg = gv_config();
    }
    if ($art === 'cloud') {
        /* Der Cloud-Takt zaehlt in MINUTEN. Mit der LAN-Grenze stuende ein
         * Cloud-Geraet zwischen zwei Abrufen dauerhaft auf veraltet. */
        return max(180, 3 * max(1, (int) $cfg['cloud_takt']) * 60);
    }
    return max(60, 3 * max(5, (int) $cfg['intervall']));
}

/**
 * Ist der Wert eines Geraets aktuell? EINE Rechnung fuer Endpunkt,
 * Oberflaeche und MQTT (M2). Bis 0.9.22 kippte MQTT 'erreichbar' schon nach
 * einem verpassten Durchlauf auf 0, waehrend der Endpunkt nach dem Alter
 * urteilte und 1 meldete (govee_agenten/mqtt, Befund 2).
 */
function gv_geraet_frisch($e, $cfg, $jetzt)
{
    $ts = isset($e['ts']) ? (int) $e['ts'] : 0;
    $grenze = gv_altersgrenze($cfg, isset($e['art']) ? (string) $e['art'] : 'lan');
    return ($ts > 0 && ($jetzt - $ts) <= $grenze) ? 1 : 0;
}

/**
 * Die Geraetewerte, wie Endpunkt, Oberflaeche und Selbstpruefung sie sehen.
 * EINE Quelle fuer alle drei.
 *
 * 'alter' wird hier zur LESEZEIT gerechnet und nicht beim Schreiben
 * eingefroren. Vorher stand im Abbild 'alter' => 0, und der Endpunkt gab genau
 * diese Null weiter: ein seit Stunden toter Dienst war damit von einer frischen
 * Messung nicht zu unterscheiden - OK=1, ALTER=0, und in der Loxone-App sah
 * alles normal aus. Gemessen am 20.08.2026 mit einem drei Stunden alten Abbild:
 * dieselbe Zeile wie im Kontrollfall mit frischem Abbild.
 *
 * Aus demselben Grund ist 'ok' abgeleitet und nicht uebernommen. Es beantwortet
 * die Frage, die der Anwender stellt - "ist dieser Wert aktuell?" -, nicht die,
 * die der Dienst beim Schreiben beantworten konnte.
 */
function gv_werte()
{
    $l = gv_loxone();
    $g = isset($l['geraete']) && is_array($l['geraete']) ? $l['geraete'] : array();
    if (!is_array($g)) {
        return array();
    }
    $cfg = gv_config();
    $jetzt = time();
    foreach ($g as $nr => $e) {
        if (!is_array($e)) {
            unset($g[$nr]);
            continue;
        }
        $ts = isset($e['ts']) ? (int) $e['ts'] : 0;
        $g[$nr]['alter'] = $ts > 0 ? max(0, $jetzt - $ts) : -1;
        $g[$nr]['ok']    = gv_geraet_frisch($e, $cfg, $jetzt);
        $g[$nr]['fehl']  = isset($e['fehl']) ? max(0, (int) $e['fehl']) : 0;
    }
    return $g;
}

/**
 * Wie lange ist die letzte Runde des Dienstes her? -1, wenn es keine gab.
 *
 * Das Lebenszeichen beantwortet etwas anderes als die Prozessnummer: ein
 * Prozess kann dastehen und nichts mehr tun. Geschrieben wird es in jeder
 * Runde von gv_zustand_schreiben().
 */
function gv_dienst_lebenszeichen()
{
    $z = gv_zustand();
    /* $ts > 0, nicht isset(): eine frische Anlage schreibt "ts": 0, und
     * isset() ist fuer 0 WAHR - gerechnet wuerde time() - 0, also die
     * Epoche. gv_werte() macht es drei Dutzend Zeilen weiter oben richtig. */
    $ts = isset($z['ts']) ? (int) $z['ts'] : 0;
    return $ts > 0 ? max(0, time() - $ts) : -1;
}

/**
 * Lebenszeichen des Abrufdienstes fuer den Miniserver (seit 0.9.27, Welle Bild 19; Entwurf Welle 19 gv, E3).
 * Seit 0.9.30 der Rundenzaehler aus zustand.json (siehe unten); bis 0.9.29 stand hier:
 * der Zeitstempel der letzten Dienstrunde aus zustand.json modulo 1000, -1 wenn der Dienst noch nie lief.
 *
 * Warum nicht ALTER: die LAN-Runde beginnt auf der ganzen Sekunde alle 'intervall' Sekunden, Loxone fragt alle
 * 60 s - der Abstand zwischen Abfrage und letzter Antwort ist bei laufendem Dienst nahezu gleich, eine
 * Analogwertvalidierung auf ALTER koennte bei gesunder Anlage melden (aus dem Code abgeleitet). Der Zeitstempel
 * der Dienstrunde wechselt dagegen in JEDER Runde, auch wenn keine Leuchte antwortet; steht der LoxBerry oder der
 * Dienst, bleibt er stehen. Modulo 1000, damit der Wert in einen kleinen Bereich passt (MaxVal 999, wie
 * Sprachsteuerung 0.12.5). Steht hinten in jeder Zeile - kein bestehender Suchtext aendert sich.
 */
function gv_zaehler()
{
    /* Seit 0.9.30 (Gruppe 3 / MQTT, Entwurf gv 2.2, E3): ein echter Rundenzaehler 0..999, den der Dienst in jeder
     * LAN-Runde in zustand.json fortschreibt (gv_zustand_schreiben()), -1 solange keiner da ist ("Dienst lief nie").
     * EINE Quelle fuer HTTP (ZAEHLER) und MQTT (status/zaehler). Bis 0.9.29: Zeitstempel der Runde modulo 1000 - bei
     * einem Abfragetakt von 1000, 2000 oder 3000 s stand der Wert nahezu still, die Analogwertvalidierung meldete bei
     * gesunder Anlage. */
    $z = gv_zustand();
    return (isset($z['zaehler']) && is_numeric($z['zaehler']) && (int) $z['zaehler'] >= 0)
        ? ((int) $z['zaehler']) % 1000 : -1;
}

/* 24-Stunden-Verlauf je Leuchte: 96 Viertelstunden als Kette von Hexziffern, die letzte ist die Viertelstunde 'bis'
 * (Unixzeit / 900). Bits: 1 ein, 2 aus, 4 keine Antwort, 8 erreichbar ohne Schaltzustand; 0 = nicht gefragt. */
define('GV_VERLAUF_SLOT', 900);
define('GV_VERLAUF_ANZAHL', 96);

function gv_verlauf_datei()
{
    return gv_paths()['datadir'] . '/verlauf.json';
}

/** Der gespeicherte Verlauf: Nummer => array('bis', 'z'); Unbrauchbares faellt weg. */
function gv_verlauf_lesen()
{
    $aus = array();
    foreach (gv_json_lesen(gv_verlauf_datei()) as $nr => $e) {
        if (is_int($nr) && is_array($e) && isset($e['bis'], $e['z']) && is_int($e['bis']) && is_string($e['z'])
            && preg_match('/^[0-9a-f]{1,' . GV_VERLAUF_ANZAHL . '}\z/', $e['z'])) {
            $aus[$nr] = array('bis' => $e['bis'], 'z' => $e['z']);
        }
    }
    return $aus;
}

/** Eine Messung eintragen. Bei zurueckgestellter Uhr entfallen die Viertelstunden, die jetzt in der Zukunft laegen. */
function gv_verlauf_fort($e, $slot, $bit)
{
    if ($e !== null && $slot < $e['bis']) {
        $z = (string) substr($e['z'], 0, max(0, strlen($e['z']) - ($e['bis'] - $slot)));
        $e = $z === '' ? null : array('bis' => $slot, 'z' => $z);
    }
    if ($e === null || $slot - $e['bis'] >= GV_VERLAUF_ANZAHL) {
        return array('bis' => $slot, 'z' => dechex($bit));
    }
    if ($slot === $e['bis']) {
        return array('bis' => $slot, 'z' => substr($e['z'], 0, -1) . dechex(hexdec(substr($e['z'], -1)) | $bit));
    }
    $z = $e['z'] . str_repeat('0', $slot - $e['bis'] - 1) . dechex($bit);
    return array('bis' => $slot, 'z' => substr($z, -GV_VERLAUF_ANZAHL));
}

/** Nach einer Runde: die gefragten Leuchten eintragen; geschrieben wird nur eine neue Viertelstunde oder ein neuer Zustand darin. */
function gv_verlauf_merken(array $geraete, array $gefragt, $jetzt)
{
    static $v = null;
    if ($v === null) { $v = gv_verlauf_lesen(); }
    $neu = array_intersect_key($v, $geraete);
    $slot = (int) floor($jetzt / GV_VERLAUF_SLOT);
    foreach ($geraete as $nr => $g) {
        if (!isset($gefragt[$nr])) { continue; }
        $bit = empty($g['ok']) ? 4 : (!isset($g['an']) ? 8 : ($g['an'] ? 1 : 2));
        $neu[$nr] = gv_verlauf_fort(isset($neu[$nr]) ? $neu[$nr] : null, $slot, $bit);
    }
    if ($neu !== $v) {
        $v = $neu;
        gv_json_schreiben(gv_verlauf_datei(), $neu ?: new stdClass());
    }
}

/** Alter des Abbilds in Sekunden, oder -1 wenn es keines gibt. */
function gv_alter()
{
    $l = gv_loxone();
    /* Siehe gv_dienst_lebenszeichen(): "ts": 0 heisst "noch nie", nicht
     * "1970". Dieser Wert geht als ALTER= auch an den Miniserver - vor dem
     * ersten Abruf sprang ein virtueller Eingang sonst auf 1,7 Milliarden. */
    $ts = isset($l['ts']) ? (int) $l['ts'] : 0;
    return $ts > 0 ? max(0, time() - $ts) : -1;
}

/**
 * Eine Dauer in Sekunden als Zahl und Einheit, getrennt.
 *
 * Getrennt, weil die Kacheln der Oberflaeche die Zahl gross und die Einheit
 * klein darunter setzen; ein fertiger Satz passte dort nicht hinein. Der
 * Endpunkt und der Reiter Test rechnen weiter in Sekunden - eine Maschine
 * liest keine Stunden.
 *
 * @param int $sek Dauer in Sekunden, negativ heisst "noch nie".
 * @return array array(Zahl als Zeichenkette, Einheit als Klartext)
 */
function gv_dauer($sek)
{
    $sek = (int) $sek;
    if ($sek < 0) {
        return array('&ndash;', gv_klartext('ALLG.NIE'));
    }
    if ($sek < 60) {
        return array((string) $sek,
                     gv_klartext($sek === 1 ? 'ALLG.SEKUNDE' : 'ALLG.SEKUNDEN'));
    }
    if ($sek < 3600) {
        $n = (int) floor($sek / 60);
        return array((string) $n, gv_klartext($n === 1 ? 'ALLG.MINUTE' : 'ALLG.MINUTEN'));
    }
    if ($sek < 86400) {
        $n = (int) floor($sek / 3600);
        return array((string) $n, gv_klartext($n === 1 ? 'ALLG.STUNDE' : 'ALLG.STUNDEN'));
    }
    $n = (int) floor($sek / 86400);
    return array((string) $n, gv_klartext($n === 1 ? 'ALLG.TAG' : 'ALLG.TAGE'));
}

/* ==================================================================
 * Protokollierung
 * ================================================================== */

function gv_log($text)
{
    $p = gv_paths();
    if (!is_dir($p['logdir'])) {
        @mkdir($p['logdir'], 0775, true);
    }
    /* log/plugins liegt auf einer Ramdisk. Eine unbegrenzt wachsende Logdatei
     * frisst deshalb Arbeitsspeicher, nicht Plattenplatz - Rotation ist hier
     * kein Feinschliff. */
    clearstatcache(true, $p['log']);
    if (is_file($p['log']) && filesize($p['log']) > 512000) {
        $rest = array_slice(file($p['log'], FILE_IGNORE_NEW_LINES) ?: array(), -400);
        @file_put_contents($p['log'], implode("\n", $rest) . "\n");
    }
    @file_put_contents($p['log'], '[' . date('Y-m-d H:i:s') . '] ' . $text . "\n", FILE_APPEND);
}

/** Dieselbe Meldung hoechstens einmal je Zeitfenster. */
function gv_log_gebremst($schluessel, $text, $sekunden = 3600)
{
    $f = gv_paths()['datadir'] . '/.meld_' . preg_replace('/[^a-z0-9_]/i', '', $schluessel);
    $letzte = is_file($f) ? (int) @file_get_contents($f) : 0;
    if (time() - $letzte >= $sekunden) {
        @file_put_contents($f, (string) time());
        gv_log($text);
    }
}

/**
 * Die letzten $anzahl Zeilen einer Datei, neueste zuerst.
 *
 * Rueckwaerts mit fseek, nicht file() und nicht exec("tail"). Gemessen an
 * 12.000 Zeilen (610 kB), je 20 Durchlaeufe: file() 0,37 ms und 2048 kB,
 * tail 2,17 ms, fseek 0,05 ms und 0 kB. Ein Prozessstart kostet mehr, als das
 * Einlesen je gespart hat.
 */
function gv_log_ende($datei, $anzahl = 400, $block = 8192)
{
    $fp = @fopen($datei, 'rb');
    if ($fp === false) {
        return array();
    }
    fseek($fp, 0, SEEK_END);
    $pos = ftell($fp);
    $puffer = '';
    $zeilen = array();
    while ($pos > 0 && count($zeilen) <= $anzahl) {
        $lese = (int) min($block, $pos);
        $pos -= $lese;
        fseek($fp, $pos, SEEK_SET);
        $puffer = fread($fp, $lese) . $puffer;
        $zeilen = explode("\n", $puffer);
    }
    fclose($fp);
    $zeilen = array_values(array_filter(array_map('rtrim', $zeilen), 'strlen'));
    return array_slice(array_reverse($zeilen), 0, $anzahl);
}

/* ==================================================================
 * Dienst
 * ================================================================== */

function gv_dienst_pid()
{
    $f = gv_paths()['datadir'] . '/dienst.pid';
    if (!is_file($f)) {
        return 0;
    }
    $pid = (int) trim((string) @file_get_contents($f));
    if ($pid <= 0 || !is_dir('/proc/' . $pid)) {
        return 0;
    }
    /* Argumentweise pruefen, nicht die ganze Befehlszeile durchsuchen:
     * /proc/<pid>/cmdline trennt die Argumente mit Nullbytes, ein grep
     * darueber traefe auch einen Editor mit geoeffneter Datei.
     *
     * Verglichen wird der ganze PFAD, nicht nur der Dateiname. Bis 0.9.18
     * stand hier basename($args[1]) - damit galt auch der Dienst einer
     * ZWEITEN Installation (govee_01) oder eines ausgepackten Archivs als
     * "unser" Dienst, und die Oberflaeche zeigte ihn samt seiner Nummer an.
     * Dieselbe Bauart wie der Befund der Klasse F in preupgrade.sh
     * (Bestand-2026-09-18/klasse-F, 18.09.2026). */
    $erwartet = gv_paths()['bindir'] . '/govee_dienst.php';
    $roh = (string) @file_get_contents('/proc/' . $pid . '/cmdline');
    /* Das abschliessende Nullbyte abschneiden, sonst zaehlte es als leeres
     * letztes Argument. */
    $args = explode("\0", rtrim($roh, "\0"));
    if (!isset($args[1]) || $args[1] === '') {
        return 0;
    }
    /* Genau zwei Argumente: ein Einmallauf wie 'php <dienst> --einmal' ist
     * kein Dienst (Regeln/06, argumentweise Erkennung). Bis 0.9.20 zeigte die
     * Oberflaeche ihn mit seiner Nummer als laufenden Dienst (in WSL gemessen,
     * Pruefung-Govee-0.9.21, Fall D6). */
    if (count($args) > 2) {
        return 0;
    }
    if (!preg_match('#(^|/)php[0-9.]*$#', isset($args[0]) ? $args[0] : '')) {
        return 0;
    }
    $ziel = $args[1];
    if (substr($ziel, 0, 1) !== '/') {
        /* Relativer Aufruf: gegen das Arbeitsverzeichnis des Prozesses
         * aufloesen. dienst.sh startet absolut, ein Start von Hand nicht. */
        $wd = @readlink('/proc/' . $pid . '/cwd');
        if (!is_string($wd) || $wd === '') {
            return 0;
        }
        $ziel = preg_replace('/ \(deleted\)$/', '', $wd) . '/' . $ziel;
    }
    if ($ziel !== $erwartet) {
        /* Zweiter Versuch ueber die aufgeloesten Pfade: ein Symlink im Weg
         * darf einen laufenden Dienst nicht unsichtbar machen. */
        $r1 = @realpath($ziel);
        $r2 = @realpath($erwartet);
        if ($r1 === false || $r2 === false || $r1 !== $r2) {
            return 0;
        }
    }
    return $pid;
}

/**
 * Laeuft der Dienst? Gefragt wird seine SPERRE (dienst.sperre im
 * Datenordner, die bin/govee_dienst.php mit flock haelt, solange er lebt),
 * nicht PID-Datei oder Port (C3). Die PID-Datei fehlte nach einem
 * Doppelstart, obwohl der Dienst lief (govee_agenten/code, Befund 2), und der
 * Port sagt nichts: UDP 4002 laesst sich neben dem Dienst ein zweites Mal
 * binden (Befund 3).
 *
 * Nicht blockierend versucht und sofort wieder freigegeben. Die Datei wird
 * nie angelegt - der unangemeldete Endpunkt legt nichts an. Rueckgabe 1
 * laeuft, 0 laeuft nicht oder nicht feststellbar; dann wird nichts
 * eingereiht.
 */
function gv_dienst_laeuft()
{
    $f = gv_paths()['datadir'] . '/dienst.sperre';
    if (!is_file($f)) {
        return 0;
    }
    $h = @fopen($f, 'r');
    if ($h === false) {
        return 0;
    }
    $blockiert = 0;
    $frei = @flock($h, LOCK_EX | LOCK_NB, $blockiert);
    if ($frei) {
        flock($h, LOCK_UN);
    }
    fclose($h);
    return (!$frei && $blockiert) ? 1 : 0;
}

/** 1 = soll laufen; auch nach einem gescheiterten Start, vor dem es soll_laufen noch nicht gab (bin/dienst.sh). */
function gv_dienst_soll()
{
    $d = gv_paths()['datadir'];
    return is_file($d . '/soll_laufen') || is_file($d . '/start_gescheitert') ? 1 : 0;
}

/**
 * Liegt die Marke "Aktualisierung laeuft"?
 *
 * Rueckgabe array(liegt, gueltig, alter). "liegt" sagt, ob die Datei da ist,
 * "gueltig", ob bin/dienst.sh den Start deswegen abweist. Beides getrennt,
 * weil eine liegengebliebene Marke ein anderer Befund ist als eine laufende
 * Aktualisierung - im Reiter Test steht zu jedem Fall ein eigener Satz.
 *
 * Die Datei liegt NEBEN dem Datenordner (data/plugins/<ordner>.upgrade_laeuft),
 * weil purge_installation den Ordner beim Upgrade abraeumt. Die Grenzen - 3600 s
 * Alter und 300 s Vorlauf "aus der Zukunft" - sind dieselben wie in
 * bin/dienst.sh, marke_sperrt(); wer eine der beiden aendert, aendert beide.
 * Der Vorlauf ist gemessen, nicht geschaetzt: die Uhr kann nach dem Setzen
 * der Marke ein Stueck zurueckspringen (in WSL bis 0,64 s), und mit "keine
 * Sekunde Zukunft" fiel die Marke dann kurz aus (Pruefung-Govee-0.9.20,
 * Faelle P1/P2; bei VolkswagenID in 2 von 26 Eichlaeufen). Das angezeigte
 * Alter ist in diesem Fall 0, nicht negativ.
 *
 * ctype_digit waere hier falsch: ctype ist eine Erweiterung, die nicht
 * garantiert geladen ist (Regeln/02). Deshalb preg_match.
 */
function gv_upgrade_marke()
{
    $p = gv_paths();
    if ($p['home'] === '') {
        return array(0, 0, -1);
    }
    $f = $p['home'] . '/data/plugins/' . $p['plugin'] . '.upgrade_laeuft';
    if (!is_file($f)) {
        return array(0, 0, -1);
    }
    $roh = trim((string) @file_get_contents($f));
    if ($roh === '' || !preg_match('/^[0-9]+$/', $roh)) {
        return array(1, 0, -1);
    }
    $alter = time() - (int) $roh;
    if ($alter < -300 || $alter > 3600) {
        return array(1, 0, $alter);
    }
    return array(1, 1, max(0, $alter));
}

/** Unter der Update-Marke: der Satz fuer die Seite, sonst ''. */
function gv_dienst_sperre($befehl = 'restart')
{
    $p = gv_paths();
    return gesund_dienst_sperre($p['home'], $p['plugin'], $befehl);
}

/** $befehl ist 'start', 'stop' oder 'restart'. Rueckgabe: array(ok, Ausgabe) */
function gv_dienst($befehl)
{
    if (!in_array($befehl, array('start', 'stop', 'restart'), true)) {
        return array(0, 'Unbekannter Befehl.');
    }
    $sperre = gv_dienst_sperre($befehl);
    if ($sperre !== '') { return array(0, $sperre); }
    $skript = gv_paths()['bindir'] . '/dienst.sh';
    if (!is_file($skript)) {
        return array(0, 'dienst.sh nicht gefunden: ' . $skript);
    }
    $ausgabe = array();
    $code = 0;
    @exec(escapeshellcmd($skript) . ' ' . escapeshellarg($befehl) . ' 2>&1', $ausgabe, $code);
    if ($befehl === 'stop' && $code === 0) { gv_ansage_still(); }
    return array($code === 0 ? 1 : 0, implode("\n", $ausgabe));
}

/* ==================================================================
 * Befehlswarteschlange
 *
 * Sowohl der Miniserver-Endpunkt als auch der Reiter Test setzen Befehle ueber
 * diese eine Funktion ab. Zwei Kopien derselben Logik laufen zwangslaeufig
 * auseinander.
 *
 * Rueckgabe: array(ok, Meldung). ok = 1 erledigt, 0 abgelehnt,
 * 2 eingereiht, aber ohne Antwort in der Wartezeit - Ergebnis unbekannt.
 * Es wird nie ein Erfolg gemeldet, den niemand geprueft hat.
 * ================================================================== */

/* Obergrenze fuer eine Wartezeit, die aus einer Web-Anfrage kommt: der
 * Webserver bricht typischerweise nach 15 bis 30 Sekunden mit 504 ab. */
define('GV_WARTEN_WEB', 10);

/* ==================================================================
 * Befehlsbremse (X-7, Entscheidung 19 vom 01.10.2026)
 *
 * Derselbe Sollwert innerhalb von GV_BREMSE_S Sekunden geht nicht erneut
 * hinaus; der Endpunkt antwortet SET;OK=1;...;UNVERAENDERT=1. Ein Loxone-
 * Ausgang, der bei jeder Aenderung eines Eingangs denselben Wert neu sendet,
 * schickte sonst jedes Mal ein UDP-Paket an die Leuchte bzw. eine Anfrage
 * an die Govee-Cloud (deren Anfragegrenze gilt fuer das ganze Konto).
 *
 * Nur Sollwerte (ein, aus, hell, kelvin, farbe); Szenen, Musik, Balken,
 * Segmente und rohe ptReal-Befehle sind Ereignisse und gehen immer hinaus.
 * Kein Mindestabstand fuer einen ANDEREN Wert (kein 429). Vorbild EVCC 0.9.37.
 * ================================================================== */
define('GV_BREMSE_S', 60);

/** Groesse und Wert eines Sollwert-Befehls - array(groesse, wert) - oder null fuer ein Ereignis. */
function gv_bremse_wert(array $b)
{
    $a = isset($b['aktion']) ? (string) $b['aktion'] : '';
    if ($a === 'ein' || $a === 'aus') {
        return array('an', $a === 'ein' ? '1' : '0');
    }
    if (($a === 'hell' || $a === 'kelvin') && isset($b['wert'])) {
        return array($a, (string) (int) $b['wert']);
    }
    if ($a === 'farbe') {
        if (isset($b['r'], $b['g'], $b['b'])) {
            return array('farbe', sprintf('%02x%02x%02x', (int) $b['r'], (int) $b['g'], (int) $b['b']));
        }
        if (isset($b['wert'])) {
            return array('farbe', sprintf('%06x', (int) $b['wert']));
        }
    }
    return null;
}

/** Die Leuchtennummern, die ein Befehl trifft (nur eingerichtete; "alle" = jede). */
function gv_bremse_ziele(array $b, $cfg)
{
    $g = gv_geraete($cfg);
    if (isset($b['geraet']) && $b['geraet'] === 'alle') {
        return array_keys($g);
    }
    $nr = isset($b['geraet']) ? (int) $b['geraet'] : 0;
    return isset($g[$nr]) ? array($nr) : array();
}

/** Den Merker oeffnen und sperren (LOCK_EX). Rueckgabe: Handle oder false (dann faellt die Bremse geschlossen aus). */
function gv_bremse_oeffnen()
{
    $f = gv_paths()['datadir'] . '/befehlsbremse.json';
    clearstatcache(true, $f);
    if (is_link($f) || (file_exists($f) && !is_file($f))) {
        return false;
    }
    $fh = @fopen($f, 'c+');
    if ($fh === false) {
        return false;
    }
    if (!@flock($fh, LOCK_EX)) {
        @fclose($fh);
        return false;
    }
    return $fh;
}

function gv_bremse_lesen($fh)
{
    @rewind($fh);
    $d = json_decode((string) @stream_get_contents($fh), true);
    return is_array($d) ? $d : array();
}

/**
 * Darf der Befehl hinaus? Rueckgabe array('stand' => frei|gleich|merker, 'seit' => Sekunden).
 *   frei    senden (kein Sollwert, kein Ziel, anderer oder alter Wert)
 *   gleich  derselbe Wert ging an JEDES Ziel vor weniger als GV_BREMSE_S s
 *   merker  der Merker laesst sich nicht oeffnen - geschlossen ausfallen (503)
 */
function gv_bremse_pruefen(array $b, $cfg)
{
    $frei = array('stand' => 'frei', 'seit' => 0);
    $w = gv_bremse_wert($b);
    if ($w === null) {
        return $frei;
    }
    $ziele = gv_bremse_ziele($b, $cfg);
    if (!$ziele) {
        return $frei;       // unbekannte Leuchte: gv_befehl_absetzen() meldet es
    }
    $fh = gv_bremse_oeffnen();
    if ($fh === false) {
        return array('stand' => 'merker', 'seit' => 0);
    }
    $m = gv_bremse_lesen($fh);
    @flock($fh, LOCK_UN);
    @fclose($fh);
    $jetzt = time();
    $seit = 0;
    foreach ($ziele as $nr) {
        $k = $nr . '|' . $w[0];
        if (!isset($m[$k]) || !is_array($m[$k]) || !isset($m[$k]['w'], $m[$k]['t'])
            || (string) $m[$k]['w'] !== $w[1]) {
            return $frei;
        }
        $s = $jetzt - (int) $m[$k]['t'];
        /* Ein Stand aus der Zukunft (Uhrsprung) bremst nicht. */
        if ($s < 0 || $s >= GV_BREMSE_S) {
            return $frei;
        }
        $seit = max($seit, $s);
    }
    return array('stand' => 'gleich', 'seit' => $seit);
}

/**
 * Den GESENDETEN Wert merken - nur nach Rueckgabe 1 des Dienstes. Ein Wert
 * macht die Groessen ungueltig, die er mit veraendern kann: ein, aus und hell 0
 * alle anderen; hell, kelvin und farbe schalten eine Leuchte womoeglich ein;
 * kelvin und farbe verdraengen einander. Ein Ereignis (Szene, Musik, Segment)
 * verwirft alle Merker seiner Leuchten. Rueckgabe: true, wenn geschrieben.
 *
 * $teil (0.9.34): geraet=alle, und nicht jede Leuchte hat bestaetigt. Dann wird der Wert NICHT gemerkt - sonst kaeme die
 * Wiederholung binnen 60 s als "unveraendert" zurueck, und die Leuchte, die fehlte, bliebe dunkel. Zugleich fallen die
 * alten Staende derselben Groesse: die Leuchten stehen jetzt verschieden, und ein "gleicher Wert" sagt nichts mehr.
 */
function gv_bremse_merken(array $b, $cfg, $teil = false)
{
    $w = gv_bremse_wert($b);
    if ($w === null) {
        return gv_bremse_verwerfen($b, $cfg);
    }
    $ziele = gv_bremse_ziele($b, $cfg);
    if (!$ziele) {
        return true;
    }
    $fh = gv_bremse_oeffnen();
    if ($fh === false) {
        return false;
    }
    $m = gv_bremse_lesen($fh);
    $jetzt = time();
    foreach ($m as $k => $e) {      // Abgelaufenes faellt heraus - die Datei bleibt klein.
        if (!is_array($e) || !isset($e['t']) || $jetzt - (int) $e['t'] >= GV_BREMSE_S
            || $jetzt - (int) $e['t'] < 0) {
            unset($m[$k]);
        }
    }
    $verdraengt = array('an' => array('hell', 'kelvin', 'farbe'),
                        'hell' => $w[1] === '0' ? array('an', 'kelvin', 'farbe') : array('an'),
                        'kelvin' => array('an', 'farbe'), 'farbe' => array('an', 'kelvin'));
    foreach ($ziele as $nr) {
        foreach ($verdraengt[$w[0]] as $v) {
            unset($m[$nr . '|' . $v]);
        }
        if ($teil) {
            unset($m[$nr . '|' . $w[0]]);
            continue;
        }
        $m[$nr . '|' . $w[0]] = array('w' => $w[1], 't' => $jetzt);
    }
    $js = (string) json_encode($m);
    $ok = @ftruncate($fh, 0) && @rewind($fh) && @fwrite($fh, $js) === strlen($js) && @fflush($fh);
    @flock($fh, LOCK_UN);
    @fclose($fh);
    return $ok;
}

/** Alle Merker der getroffenen Leuchten verwerfen; Abruf und Suche veraendern nichts. */
function gv_bremse_verwerfen(array $b, $cfg)
{
    if (in_array(isset($b['aktion']) ? $b['aktion'] : '', array('abruf', 'suche'), true)) {
        return true;
    }
    $ziele = gv_bremse_ziele($b, $cfg);
    if (!$ziele) {
        return true;
    }
    $fh = gv_bremse_oeffnen();
    if ($fh === false) {
        return false;
    }
    $m = gv_bremse_lesen($fh);
    foreach ($ziele as $nr) {
        foreach (array('an', 'hell', 'kelvin', 'farbe') as $g) {
            unset($m[$nr . '|' . $g]);
        }
    }
    $js = (string) json_encode($m);
    $ok = @ftruncate($fh, 0) && @rewind($fh) && @fwrite($fh, $js) === strlen($js) && @fflush($fh);
    @flock($fh, LOCK_UN);
    @fclose($fh);
    return $ok;
}

function gv_befehl_absetzen($befehl, $wartezeit = null)
{
    $p = gv_paths();
    $cfg = gv_config();
    if ($wartezeit === null) {
        $wartezeit = (int) $cfg['wartezeit'];
    }
    $wartezeit = max(0, min(GV_WARTEN_WEB, (int) $wartezeit));

    /* Ohne laufenden Dienst wird nichts eingereiht - dieselbe Absage wie am
     * Endpunkt (webfrontend/html/index.php, 503). Bis 0.9.20 reihten die
     * Schaltknoepfe des Reiters Test auch ohne Dienst ein: die Seite wartete,
     * meldete "Eingereiht", und der Auftrag blieb liegen, bis irgendwann ein
     * Dienst startete und die Leuchte ungefragt schaltete (in WSL gemessen,
     * Pruefung-Govee-0.9.21, Faelle K1/K2). Vorbild BatterieBMS 0.9.25 und
     * ZendureSolarFlow 0.9.26 (Entscheidung des Hausherrn 18.09.2026). */
    if (!gv_dienst_laeuft()) {
        return array(0, gv_t('TEST.M_DIENST_LAEUFT_NICHT'));
    }

    /* Seit 0.9.30 unter warteschlange/ (E1): befehle/ gehoert der Befehlsbruecke. */
    $ordner = gv_warteschlange_ordner();
    if (!is_dir($ordner) && !@mkdir($ordner, 0775, true) && !is_dir($ordner)) {
        return array(0, 'Der Ordner fuer die Warteschlange liess sich nicht anlegen: ' . $ordner);
    }
    $uhr = explode(' ', microtime());
    $kennung = sprintf('%08x%05x%03x', (int) $uhr[1], min(999999, (int) ((float) $uhr[0] * 1000000)), random_int(0, 4095));
    $datei = $ordner . '/' . $kennung . '.json';
    $tmp = $datei . '.tmp';
    /* json_encode gibt bei ungueltigem UTF-8 false zurueck. file_put_contents
     * macht daraus eine leere Zeichenkette, schreibt null Byte und meldet das
     * als Erfolg - der Rueckgabewert ist 0, nicht false, die Pruefung auf
     * "=== false" greift also nicht, und rename schiebt die leere Datei in die
     * Warteschlange. Der Dienst faende dort einen Befehl, den er nicht deuten
     * kann. Deshalb zuerst kodieren und den Rueckgabewert ansehen - so, wie
     * gv_json_schreiben() es schon immer tut. */
    /* Wann er eingereiht wurde - der Dienst verwirft daran beim Start alte
     * Auftraege (gv_alte_befehle_verwerfen() in bin/govee_dienst.php). Ohne
     * diese Angabe bliebe nur filemtime(), und das ueberlebt ein Kopieren oder
     * Zuruecksichern des Datenordners nicht (Fall K3). */
    if (!isset($befehl['ts'])) {
        $befehl['ts'] = time();
    }
    $gv_js = json_encode($befehl);
    if ($gv_js === false) {
        return array(0, 'Der Befehl liess sich nicht als JSON darstellen (ungueltiges UTF-8).');
    }
    if (@file_put_contents($tmp, $gv_js) !== strlen($gv_js) || !@rename($tmp, $datei)) {
        @unlink($tmp);
        return array(0, 'Der Befehl liess sich nicht ablegen: ' . $datei);
    }
    $antwort = $p['datadir'] . '/antworten/' . $kennung . '.json';
    for ($i = 0; $i < $wartezeit * 10; $i++) {
        if (is_file($antwort)) {
            $a = gv_json_lesen($antwort);
            @unlink($antwort);   // gelesen ist erledigt
            /* 0.9.34: dritter Wert teil = 1, wenn geraet=alle nur teilweise bestaetigt wurde (gv_antwort() im Dienst).
             * Aufrufer mit list($a, $b) bemerken davon nichts. */
            return array((int) (isset($a['ok']) ? $a['ok'] : 0),
                         (string) (isset($a['meldung']) ? $a['meldung'] : ''),
                         empty($a['teil']) ? 0 : 1);
        }
        usleep(100000);
    }
    return array(2, 'Eingereiht, aber der Dienst hat innerhalb von ' . $wartezeit . ' s nicht geantwortet.');
}

/**
 * Eine Segmentangabe der Form "1-3:ff0000,7:00ff00" auswerten.
 *
 * Pixel werden 1-basiert angegeben, weil der Anwender sie so zaehlt; intern
 * sind die Kennungen 0-basiert. Was nicht ins Muster passt, wird abgewiesen
 * und gemeldet - nie zurechtgebogen.
 *
 * Rueckgabe: array(Segmente|null, Meldung)
 */
function gv_segmente_lesen($text, $pixel)
{
    $segmente = array();
    $teile = explode(',', (string) $text);
    if (count($teile) > 20) {
        return array(null, 'Mehr als 20 Segmente sind nicht vorgesehen.');
    }
    foreach ($teile as $t) {
        $t = trim($t);
        if ($t === '') {
            continue;
        }
        if (!preg_match('/^([0-9]{1,3})(?:-([0-9]{1,3}))?:([0-9a-fA-F]{6})$/', $t, $m)) {
            return array(null, 'Der Abschnitt "' . $t . '" passt nicht ins Muster '
                . 'Pixel:RRGGBB oder VonPixel-BisPixel:RRGGBB.');
        }
        $von = (int) $m[1];
        /* Erst isset, dann vergleichen: nimmt die optionale Gruppe nicht
         * teil, fehlt $m[2] ganz - unter PHP 8 waere der Zugriff davor eine
         * Warnung. */
        $bis = (!isset($m[2]) || $m[2] === '') ? $von : (int) $m[2];
        if ($von < 1 || $bis < $von || $bis > $pixel) {
            return array(null, 'Der Abschnitt "' . $t . '" liegt ausserhalb von 1 bis ' . $pixel . '.');
        }
        $ids = array();
        for ($i = $von; $i <= $bis; $i++) {
            $ids[] = $i - 1;
        }
        $segmente[] = array('ids' => $ids, 'rgb' => array(
            hexdec(substr($m[3], 0, 2)), hexdec(substr($m[3], 2, 2)), hexdec(substr($m[3], 4, 2))));
    }
    if (!$segmente) {
        return array(null, 'Es wurde kein Segment angegeben.');
    }
    return array($segmente, '');
}

/**
 * Pflichtangaben je Aktion.
 *
 * Der Endpunkt prueft sie bereits, aber die Warteschlange liegt im
 * Dateisystem - eine unvollstaendige Datei darf keine Warnung ausloesen,
 * sondern muss eine Meldung ergeben. Rueckgabe: array(ok, Meldung).
 */
function gv_befehl_pruefen($aktion, $b)
{
    /* Pflichtangaben je Aktion. Der Endpunkt prueft sie bereits, aber die
     * Warteschlange liegt im Dateisystem - eine unvollstaendige Datei darf
     * hier keine Warnung ausloesen, sondern muss eine Meldung ergeben. */
    $braucht = array(
        'hell'    => array('wert'),
        'kelvin'  => array('wert'),
        'balken'  => array('wert'),
        /* 'farbe' nimmt entweder r/g/b oder eine Zahl - deshalb keine feste
         * Pflichtangabe, sondern die Pruefung unten. */
        /* 'szene' braucht entweder einen Namen oder eine Kennung - deshalb
         * steht sie hier nicht mit einer festen Pflichtangabe. */
        'segment' => array('segmente'),
        'pt'      => array('cmd'),
    );
    if (isset($braucht[$aktion])) {
        foreach ($braucht[$aktion] as $pflicht) {
            if (!isset($b[$pflicht])) {
                return array(0, 'Dem Befehl ' . $aktion . ' fehlt die Angabe ' . $pflicht . '.');
            }
        }
    }
    if ($aktion === 'szene' && !isset($b['name']) && !isset($b['nr'])) {
        return array(0, 'Dem Befehl szene fehlt der Name oder die Kennung.');
    }
    if ($aktion === 'farbe' && !isset($b['wert'])
        && (!isset($b['r']) || !isset($b['g']) || !isset($b['b']))) {
        return array(0, 'Dem Befehl farbe fehlen r, g und b oder die Zahl wert.');
    }
    return array(1, '');
}

/**
 * Die Nachricht fuer eine Aktion bauen - OHNE zu senden.
 *
 * Genau diese Funktion benutzen der Dienst und der Trockenlauf im Reiter
 * Test. Sie oeffnet keine Verbindung und braucht keinen laufenden Dienst;
 * gerade dann will man wissen, was ein Befehl taete.
 *
 * Rueckgabe: array(Nachricht|null, Meldung).
 */
function gv_nachricht_bauen($aktion, $g, $b, $cfg = null)
{
    if ($cfg === null) {
        $cfg = gv_config();
    }
    $nachricht = null;
    switch ($aktion) {
        /* Bei Geraeten mit dem Schalter 'pt' gehen Ein/Aus und Helligkeit als
         * ptReal-Befehl hinaus. Das README nennt es seit jeher unter den
         * bekannten Grenzen: manche Leuchten gehen nicht mit 'turn' an. Der
         * Ausweichweg lag fertig und geprueft im Code und war bis 0.9.8 ueber
         * keinen Knopf, keine Aktion und keine Vorlage auszuloesen. */
        case 'ein':
            $nachricht = $g['pt'] ? gv_pt_nachricht(gv_pt_schalten(1)) : gv_cmd_schalten(1);
            break;
        case 'aus':
            $nachricht = $g['pt'] ? gv_pt_nachricht(gv_pt_schalten(0)) : gv_cmd_schalten(0);
            break;
        case 'hell':
            $hw = (int) $b['wert'];
            if ($hw <= 0) {
                /* Loxones Lichtsteuerung schickt beim Ausschalten eine 0. Die
                 * LAN-Schnittstelle nimmt Helligkeit nur von 1 bis 100 - eine
                 * 0 ergab bisher die kleinste Stufe statt Dunkelheit, und der
                 * Anwender brauchte dafuer einen Begrenzer in Loxone. Auf
                 * diesem Weg heisst 0 jetzt aus. Der unmittelbare UDP-Weg
                 * kann das nicht: dort geht der Rohwert an die Leuchte. */
                $nachricht = $g['pt'] ? gv_pt_nachricht(gv_pt_schalten(0)) : gv_cmd_schalten(0);
                break;
            }
            $nachricht = $g['pt']
                ? gv_pt_nachricht(gv_pt_helligkeit($hw))
                : gv_cmd_helligkeit($hw);
            break;
        case 'kelvin':
            $k = (int) $b['wert'];
            if ($k < $g['kmin'] || $k > $g['kmax']) {
                return array(null, sprintf('%d K liegt ausserhalb des eingestellten Bereichs %d bis %d K.',
                    $k, $g['kmin'], $g['kmax']));
            }
            $nachricht = gv_cmd_kelvin($k);
            break;
        case 'farbe':
            if (!isset($b['r']) && isset($b['wert'])) {
                /* Farbe als eine Zahl: r*65536 + g*256 + b. Ein virtueller
                 * Ausgang traegt genau einen Analogwert, drei Kanaele passen
                 * anders nicht durch. In Loxone zum Beispiel aus drei
                 * Schiebereglern mit einer Formel I1*65536+I2*256+I3 (einen
                 * "Lichtszene-Baustein" gibt es in Config nicht; Welle Bild 19). */
                $z = max(0, min(16777215, (int) $b['wert']));
                $b['r'] = ($z >> 16) & 0xFF;
                $b['g'] = ($z >> 8) & 0xFF;
                $b['b'] = $z & 0xFF;
            }
            $nachricht = gv_cmd_farbe((int) $b['r'], (int) $b['g'], (int) $b['b']);
            break;

        case 'szene':
            /* Zwei Wege: ein Schluessel aus dem Katalog (auch aus den selbst
             * hinterlegten Szenen) ODER eine blanke Kennung 0..255. Die
             * Kennung gibt es, weil gv_pt_szene_einfach() den Befehl
             * 33 05 04 <ID> baut - fertig und geprueft, aber bis 0.9.8 nur
             * vom Selbsttest aufgerufen. Wer die Kennung seiner Leuchte
             * kennt, kommt damit ohne Katalogeintrag aus. */
            if (isset($b['nr']) && $b['nr'] !== '') {
                $id = (int) $b['nr'];
                $cmds = gv_pt_szene_einfach($id);
                if ($cmds === null) {
                    return array(null, 'Eine Szenenkennung liegt zwischen 0 und 255, angekommen ist ' . $id . '.');
                }
                $nachricht = gv_pt_nachricht($cmds);
                break;
            }
            $szenen = gv_szenen_alle($cfg);
            $s = isset($b['name']) ? (string) $b['name'] : '';
            if (!isset($szenen[$s])) {
                return array(null, 'Die Szene "' . $s . '" steht nicht im Katalog.');
            }
            $nachricht = gv_pt_nachricht($szenen[$s]['cmd']);
            break;

        case 'balken':
            if ($g['pixel'] < 1) {
                return array(null, 'Fuer ' . $g['name'] . ' ist keine Pixelzahl hinterlegt - '
                    . 'ohne sie laesst sich kein Balken bauen (Reiter Einstellungen).');
            }
            $rgb = array(0x64, 0x64, 0x00);
            if (isset($b['hex']) && preg_match('/^[0-9a-fA-F]{6}$/', (string) $b['hex'])) {
                $rgb = array(hexdec(substr($b['hex'], 0, 2)), hexdec(substr($b['hex'], 2, 2)),
                             hexdec(substr($b['hex'], 4, 2)));
            }
            $cmds = gv_pt_balken((int) $b['wert'], $rgb, $g['pixel']);
            if ($cmds === null) {
                return array(null, 'Der Balkenbefehl liess sich nicht bauen.');
            }
            $nachricht = gv_pt_nachricht($cmds);
            break;

        case 'segment':
            if ($g['pixel'] < 1) {
                return array(null, 'Fuer ' . $g['name'] . ' ist keine Pixelzahl hinterlegt.');
            }
            list($segmente, $meldung) = gv_segmente_lesen(isset($b['segmente']) ? $b['segmente'] : '',
                                                          $g['pixel']);
            if ($segmente === null) {
                return array(null, $meldung);
            }
            /* Zweites Verfahren: Segmente als Bitmaske (H70C4 und Verwandte).
             * Dort werden die Segmente ab 1 gezaehlt, nicht ab 0 - deshalb
             * die Kennungen um eins zurueckdrehen. */
            $verfahren = isset($b['verfahren']) ? (string) $b['verfahren'] : 'graffiti';
            if ($verfahren === 'maske') {
                $gruppen = array();
                foreach ($segmente as $s) {
                    $nummern = array();
                    foreach ($s['ids'] as $id) {
                        $nummern[] = $id + 1;
                    }
                    $gruppen[] = array('nummern' => $nummern, 'rgb' => $s['rgb']);
                }
                $cmds = gv_pt_segment_maske($gruppen,
                    isset($b['hgint']) ? (int) $b['hgint'] : null);
                if ($cmds === null) {
                    return array(null, 'Das Maskenverfahren fasst nur die Segmente 1 bis 16.');
                }
                $nachricht = gv_pt_nachricht($cmds);
                break;
            }
            $hg = array(0, 0, 0);
            if (isset($b['hg']) && preg_match('/^[0-9a-fA-F]{6}$/', (string) $b['hg'])) {
                $hg = array(hexdec(substr($b['hg'], 0, 2)), hexdec(substr($b['hg'], 2, 2)),
                            hexdec(substr($b['hg'], 4, 2)));
            }
            $cmds = gv_pt_graffiti(
                isset($b['bewegung']) ? (int) $b['bewegung'] : 0x09,
                isset($b['geschw']) ? (int) $b['geschw'] : 0,
                isset($b['hgint']) ? (int) $b['hgint'] : 0,
                $hg, $segmente);
            if ($cmds === null) {
                return array(null, 'Der Segmentbefehl passt nicht in die zulaessige Paketzahl.');
            }
            $nachricht = gv_pt_nachricht($cmds);
            break;

        case 'musik':
            $cmds = gv_pt_musik(isset($b['gruppe']) ? (int) $b['gruppe'] : 0x0f,
                                isset($b['art']) ? (int) $b['art'] : 0,
                                isset($b['sens']) ? (int) $b['sens'] : 0x64);
            if ($cmds === null) {
                return array(null, 'Unbekannte Befehlsgruppe fuer den Musikbetrieb.');
            }
            $nachricht = gv_pt_nachricht($cmds);
            break;

        case 'pt':
            if (empty($cfg['pt_frei'])) {
                return array(null, 'Rohe ptReal-Befehle sind gesperrt (Reiter Einstellungen).');
            }
            $roh = isset($b['cmd']) ? (array) $b['cmd'] : array();
            list($geprueft, $meldung) = gv_pt_pruefen($roh);
            if ($geprueft === null) {
                return array(null, $meldung);
            }
            $nachricht = gv_pt_nachricht($geprueft);
            break;

        default:
            return array(null, 'Unbekannte Aktion: ' . $aktion);
    }
    return array($nachricht, '');
}

/* ==================================================================
 * LAN-Schnittstelle
 *
 * Bewusst mit Datenstroemen (stream_socket_*) statt mit socket_create():
 * die Erweiterung 'sockets' ist auf einem LoxBerry nicht garantiert geladen,
 * Datenstroeme sind Kernbestandteil von PHP. Dasselbe Argument wie bei
 * mb_strlen und ctype_digit.
 * ================================================================== */

/* Obergrenze des Mitschnitts. log/plugins liegt auf einer Ramdisk - eine
 * unbegrenzt wachsende Datei frisst Arbeitsspeicher, nicht Plattenplatz. */
define('GV_MITSCHNITT_MAX', 262144);

/**
 * Ein Byte-Mitschnitt des UDP-Verkehrs.
 *
 * Bei einem nachgebauten Protokoll ist er das einzige Mittel, wenn ein Befehl
 * nichts bewirkt: er zeigt, was wirklich hinausging und was zurueckkam.
 *
 * Drei Bedingungen, alle drei aus dem Hausstandard:
 *   ab Werk aus       'mitschnitt_bis' steht auf 0
 *   laeuft von selbst ab   es ist ein Zeitpunkt, kein Schalter
 *   harte Obergrenze  bei GV_MITSCHNITT_MAX ist Schluss, mit einer letzten Zeile
 */
function gv_mitschnitt($richtung, $ip, $text, $cfg = null)
{
    if ($cfg === null) {
        $cfg = gv_config();
    }
    $bis = (int) (isset($cfg['mitschnitt_bis']) ? $cfg['mitschnitt_bis'] : 0);
    if ($bis <= 0 || time() > $bis) {
        return false;
    }
    $p = gv_paths();
    $datei = $p['logdir'] . '/mitschnitt.log';
    if (!is_dir($p['logdir'])) {
        @mkdir($p['logdir'], 0775, true);
    }
    /* Ohne diese Zeile schliesst das Tor unten nie. gv_mitschnitt() wird aus
     * gv_udp_senden() und gv_udp_horchen() gerufen, und die stehen in der
     * do...while-Schleife von bin/govee_dienst.php - EIN Prozess, der Stunden
     * lebt. PHP merkt sich die Antworten von stat(): filesize() sieht die
     * Groesse des ersten Aufrufs und danach nie wieder eine neue, denn
     * file_put_contents(..., FILE_APPEND) macht den Eintrag nicht ungueltig.
     * Die Obergrenze GV_MITSCHNITT_MAX greift dann nicht - und log/plugins
     * liegt auf einer Ramdisk, der Mitschnitt fuellt also den Arbeitsspeicher.
     * Dieselbe Zeile steht seit 0.9.11 in gv_log(); hier fehlte sie. */
    clearstatcache(true, $datei);
    $gross = is_file($datei) ? (int) @filesize($datei) : 0;
    if ($gross >= GV_MITSCHNITT_MAX) {
        return false;
    }
    $zeile = sprintf("%s %-3s %-15s %4d Byte  %s\n",
        date('H:i:s'), $richtung, $ip, strlen($text),
        preg_replace('/[\x00-\x1F\x7F]/', '.', substr($text, 0, 900)));
    if ($gross + strlen($zeile) >= GV_MITSCHNITT_MAX) {
        $zeile .= "-- Obergrenze " . GV_MITSCHNITT_MAX . " Byte erreicht, der Mitschnitt endet hier.\n";
    }
    @file_put_contents($datei, $zeile, FILE_APPEND);
    return true;
}

/** Rueckgabe: array(ok, Meldung). Ein Fehler ist ein Fehler, kein leerer Wert. */
function gv_udp_senden($ip, $port, $text)
{
    gv_mitschnitt('->', $ip, $text);
    $fehlnr = 0;
    $fehltext = '';
    $s = @stream_socket_client('udp://' . $ip . ':' . (int) $port, $fehlnr, $fehltext, 2);
    if ($s === false) {
        return array(0, gv_netzfehler($fehlnr, $fehltext, $ip));
    }
    $n = @fwrite($s, $text);
    fclose($s);
    if ($n === false || $n < strlen($text)) {
        return array(0, 'Es liessen sich nicht alle Bytes an ' . $ip . ' schreiben.');
    }
    return array(1, '');
}

/**
 * Betriebssystemfehler uebersetzen. Der nackte Errno-Text hilft niemandem:
 * ECONNREFUSED (erreichbar, aber niemand hoert) bedeutet etwas voellig
 * anderes als EHOSTUNREACH (kein Weg dorthin) oder eine Zeitueberschreitung.
 */
function gv_netzfehler($nr, $text, $ip)
{
    $nr = (int) $nr;
    if ($nr === 111) {
        return $ip . ' ist erreichbar, weist die Verbindung aber ab (ECONNREFUSED). '
             . 'Meist ist LAN Control in der Govee-App ausgeschaltet.';
    }
    if ($nr === 113) {
        return 'Kein Weg zu ' . $ip . ' (EHOSTUNREACH). Anderes Netz oder Geraet aus?';
    }
    if ($nr === 101) {
        return 'Das Netz zu ' . $ip . ' ist nicht erreichbar (ENETUNREACH).';
    }
    if ($nr === 110) {
        return 'Zeitueberschreitung zu ' . $ip . ' (ETIMEDOUT). Es antwortet nichts.';
    }
    return 'Netzfehler zu ' . $ip . ': ' . trim((string) $text) . ' (Nummer ' . $nr . ')';
}

/**
 * Auf dem Antwortport horchen.
 *
 * Rueckgabe: Liste von array('von' => IP, 'json' => Feld).
 * $sekunden ist die Gesamtdauer, $max die harte Obergrenze an Nachrichten -
 * jede Leseschleife bekommt eine Rundenobergrenze, sonst haelt eine
 * schwatzhafte Gegenstelle den Dienst fest.
 */
function gv_udp_horchen($handle, $sekunden = 2, $max = 60)
{
    $out = array();
    $ende = microtime(true) + max(0.2, (float) $sekunden);
    $runden = 0;
    while (microtime(true) < $ende && count($out) < $max && $runden < 5000) {
        $runden++;
        $rest = $ende - microtime(true);
        if ($rest <= 0) {
            break;
        }
        $lesen = array($handle);
        $schreiben = null;
        $fehler = null;
        $sek = (int) $rest;
        $usek = (int) (($rest - $sek) * 1000000);
        if (@stream_select($lesen, $schreiben, $fehler, $sek, $usek) < 1) {
            continue;
        }
        $von = '';
        $daten = @stream_socket_recvfrom($handle, 4096, 0, $von);
        if ($daten === false || $daten === '') {
            continue;
        }
        $j = json_decode($daten, true);
        if (!is_array($j)) {
            continue;   // kein JSON: kein Wert, aber auch kein Grund zum Abbruch
        }
        $von_ip = preg_replace('/:\d+$/', '', (string) $von);
        gv_mitschnitt('<-', $von_ip, $daten);
        $out[] = array('von' => $von_ip, 'json' => $j);
    }
    return $out;
}

/** Den Antwortport oeffnen. Rueckgabe: array(handle|null, Meldung) */
function gv_antwortport_oeffnen()
{
    $fehlnr = 0;
    $fehltext = '';
    $h = @stream_socket_server('udp://0.0.0.0:' . GV_PORT_ANTWORT, $fehlnr, $fehltext,
                               STREAM_SERVER_BIND);
    if ($h === false) {
        /* Einen Zweig "Nummer 98 = Port belegt, also laeuft der Dienst" gibt
         * es nicht mehr (C3): PHP setzt auf UDP SO_REUSEADDR, ein zweites
         * Binden neben dem Dienst gelingt, und scheitert es an einem fremden
         * Sockel, kommt Nummer 0 (in WSL gemessen, govee_agenten/code,
         * Befund 3). Ob der Dienst laeuft, sagt gv_dienst_laeuft(). */
        return array(null, 'Der Antwortport ' . GV_PORT_ANTWORT . ' liess sich nicht oeffnen: '
            . trim((string) $fehltext) . ' (Nummer ' . (int) $fehlnr . ')');
    }
    stream_set_blocking($h, false);
    return array($h, '');
}

/**
 * Geraetesuche per Multicast.
 *
 * Rueckgabe: array(Liste, Meldung). Die Liste enthaelt je Geraet
 * ip, sku, device, hardware, software.
 */
function gv_suche($sekunden = 3)
{
    list($h, $meldung) = gv_antwortport_oeffnen();
    if ($h === null) {
        return array(array(), $meldung);
    }
    $frage = json_encode(array('msg' => array(
        'cmd'  => 'scan',
        'data' => array('account_topic' => 'reserve'),
    )));
    list($ok, $fehler) = gv_udp_senden(GV_MULTICAST, GV_PORT_SUCHE, $frage);
    if (!$ok) {
        fclose($h);
        return array(array(), $fehler);
    }
    $antworten = gv_udp_horchen($h, $sekunden, 60);
    fclose($h);

    $liste = array();
    foreach ($antworten as $a) {
        $m = isset($a['json']['msg']) && is_array($a['json']['msg']) ? $a['json']['msg'] : array();
        $d = isset($m['data']) && is_array($m['data']) ? $m['data'] : array();
        if (!isset($m['cmd']) || $m['cmd'] !== 'scan') {
            continue;
        }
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
    return array(array_values($liste), '');
}

/**
 * Eine Adresse aus der Geraeteliste in eine IPv4-Adresse aufloesen (C6).
 *
 * Die Oberflaeche nimmt als Adresse auch einen Rechnernamen an. Die Leuchte
 * antwortet aber immer von ihrer IP, und daran werden die Antworten
 * zugeordnet - bis 0.9.22 galt eine unter ihrem Namen eingetragene Leuchte
 * deshalb dauerhaft als "nicht erreichbar", obwohl sie antwortete
 * (govee_agenten/code, Befund 6). Aufgeloest wird bei jedem Aufruf, also je
 * Runde. Rueckgabe: die erste IPv4-Adresse oder '' (nicht aufloesbar).
 */
function gv_adresse_aufloesen($adresse)
{
    $adresse = trim((string) $adresse);
    if ($adresse === '') {
        return '';
    }
    if (preg_match(gv_regeln()['ip4'], $adresse)) {
        return $adresse;
    }
    $ips = @gethostbynamel($adresse);
    return (is_array($ips) && $ips) ? (string) $ips[0] : '';
}

/**
 * devStatus abfragen. Rueckgabe: array(Werte|null, Meldung).
 *
 * Ein Geraet, das nicht antwortet, liefert null - keine erfundene Null.
 */
function gv_status_abfragen($ip, $sekunden = 2)
{
    $ziel = gv_adresse_aufloesen($ip);
    if ($ziel === '') {
        return array(null, 'Der Name ' . $ip . ' ist nicht aufloesbar - die Leuchte laesst sich so nicht fragen.');
    }
    list($h, $meldung) = gv_antwortport_oeffnen();
    if ($h === null) {
        return array(null, $meldung);
    }
    list($ok, $fehler) = gv_udp_senden($ziel, GV_PORT_BEFEHL,
        json_encode(array('msg' => array('cmd' => 'devStatus', 'data' => new stdClass()))));
    if (!$ok) {
        fclose($h);
        return array(null, $fehler);
    }
    $antworten = gv_udp_horchen($h, $sekunden, 20);
    fclose($h);
    foreach ($antworten as $a) {
        if ($a['von'] !== $ziel) {
            continue;   // die Antwort eines anderen Geraets gehoert nicht hierher
        }
        $m = isset($a['json']['msg']) && is_array($a['json']['msg']) ? $a['json']['msg'] : array();
        $d = isset($m['data']) && is_array($m['data']) ? $m['data'] : array();
        if (!isset($m['cmd']) || $m['cmd'] !== 'devStatus') {
            continue;
        }
        $farbe = isset($d['color']) && is_array($d['color']) ? $d['color'] : array();
        return array(array(
            'an'     => isset($d['onOff']) ? (int) $d['onOff'] : null,
            'hell'   => isset($d['brightness']) ? (int) $d['brightness'] : null,
            'kelvin' => isset($d['colorTemInKelvin']) ? (int) $d['colorTemInKelvin'] : null,
            'r'      => isset($farbe['r']) ? (int) $farbe['r'] : null,
            'g'      => isset($farbe['g']) ? (int) $farbe['g'] : null,
            'b'      => isset($farbe['b']) ? (int) $farbe['b'] : null,
        ), '');
    }
    return array(null, 'Keine Antwort von ' . $ip . ' innerhalb von ' . $sekunden . ' s. '
        . 'Steht LAN Control in der Govee-App auf ein?');
}

/* ---------------- Die vier dokumentierten Befehle ---------------- */

function gv_msg($cmd, $data)
{
    return json_encode(array('msg' => array('cmd' => $cmd, 'data' => $data)));
}

function gv_cmd_schalten($an)
{
    return gv_msg('turn', array('value' => $an ? 1 : 0));
}

function gv_cmd_helligkeit($wert)
{
    return gv_msg('brightness', array('value' => max(1, min(100, (int) $wert))));
}

function gv_cmd_farbe($r, $g, $b)
{
    return gv_msg('colorwc', array(
        'color'            => array('r' => (int) $r, 'g' => (int) $g, 'b' => (int) $b),
        'colorTemInKelvin' => 0,
    ));
}

function gv_cmd_kelvin($k)
{
    return gv_msg('colorwc', array(
        'color'            => array('r' => 0, 'g' => 0, 'b' => 0),
        'colorTemInKelvin' => (int) $k,
    ));
}

/* ==================================================================
 * ptReal - die BLE-Befehle ueber die LAN-Schnittstelle
 * ================================================================== */

/**
 * Ein 20-Byte-Paket bauen: bis zu 19 Nutzbytes, mit Nullen aufgefuellt,
 * dahinter die XOR-Pruefsumme ueber genau diese 19 Bytes, base64-kodiert.
 *
 * Geprueft gegen die Beispiele des Forumsbeitrags - siehe
 * gv_selbsttest_faelle().
 */
function gv_pt_paket($bytes)
{
    $b = array_values(array_map('intval', $bytes));
    if (count($b) > 19) {
        return null;   // passt nicht in ein Paket: Fehler, nicht abschneiden
    }
    while (count($b) < 19) {
        $b[] = 0;
    }
    $x = 0;
    $roh = '';
    foreach ($b as $v) {
        $v = $v & 0xFF;
        $x ^= $v;
        $roh .= chr($v);
    }
    return base64_encode($roh . chr($x));
}

/**
 * Eine laengere Nutzlast auf a3-Pakete verteilen.
 *
 *   a3 00 01 <Anzahl> <15 Datenbytes>   Pruefsumme
 *   a3 <Nr>           <17 Datenbytes>   Pruefsumme
 *   a3 ff             <17 Datenbytes>   Pruefsumme     (letztes Paket)
 *
 * Mindestens zwei Pakete: so macht es die Govee-App in ALLEN protokollierten
 * Beispielen, auch wenn die Nutzlast in eines passen wuerde. Ob ein Geraet
 * auch mit einem einzigen auskaeme, ist nicht gemessen - deshalb wird die
 * gemessene Form nachgebaut und nicht die vermutete.
 */
function gv_pt_multi($nutzlast)
{
    $n = count($nutzlast);
    $pakete = 2;
    if ($n > 15) {
        $pakete = 1 + (int) ceil(($n - 15) / 17);
    }
    if ($pakete > 20) {
        return null;   // harte Obergrenze; so lange Befehle gibt es nicht
    }
    $hol = function ($von, $wieviel) use ($nutzlast, $n) {
        $t = array();
        for ($i = $von; $i < $von + $wieviel; $i++) {
            $t[] = $i < $n ? ($nutzlast[$i] & 0xFF) : 0;
        }
        return $t;
    };
    $out = array();
    $out[] = gv_pt_paket(array_merge(array(0xa3, 0x00, 0x01, $pakete), $hol(0, 15)));
    for ($i = 1; $i < $pakete; $i++) {
        $nr = ($i === $pakete - 1) ? 0xff : $i;
        $out[] = gv_pt_paket(array_merge(array(0xa3, $nr), $hol(15 + 17 * ($i - 1), 17)));
    }
    foreach ($out as $p) {
        if ($p === null) {
            return null;
        }
    }
    return $out;
}

/**
 * Der Anstossbefehl, der den Graffiti-Betrieb einschaltet. Er wird in allen
 * protokollierten Segmentbefehlen als letzter mitgeschickt.
 */
function gv_pt_anstoss()
{
    return gv_pt_paket(array(0x33, 0x05, 0x0a, 0x20, 0x03));
}

/** Eine Szene mit Kennung unter 256: 33 05 04 <ID>. */
function gv_pt_szene_einfach($id)
{
    $id = (int) $id;
    if ($id < 0 || $id > 255) {
        return null;
    }
    return array(gv_pt_paket(array(0x33, 0x05, 0x04, $id)));
}

/** Ein/Aus als ptReal-Befehl: 33 01 <01|00>. */
function gv_pt_schalten($an)
{
    return array(gv_pt_paket(array(0x33, 0x01, $an ? 0x01 : 0x00)));
}

/** Helligkeit als ptReal-Befehl: 33 04 <0..64 hex>, also 0 bis 100 Prozent. */
function gv_pt_helligkeit($prozent)
{
    $p = max(0, min(100, (int) $prozent));
    return array(gv_pt_paket(array(0x33, 0x04, (int) round($p * 0x64 / 100))));
}

/**
 * Die Bewegungsarten des Graffiti-Betriebs.
 * Aus dem Forumsbeitrag; gemessen an der H6076-Stehlampe.
 */
function gv_bewegungsmodi()
{
    return array(
        0x0a => 'GV_BEW.RUNTER',
        0x09 => 'GV_BEW.HOCH',
        0x02 => 'GV_BEW.ZYKLUS',
        0x13 => 'GV_BEW.VERBLASSEN',
        0x0f => 'GV_BEW.FUNKELN',
        0x14 => 'GV_BEW.ATMEN',
    );
}

/**
 * Segment- beziehungsweise Pixelsteuerung (Graffiti-Betrieb).
 *
 * Nutzlast:
 *   03 <Bewegung> <Geschw> <HgIntens> <HgR> <HgG> <HgB> <AnzSegmente>
 *   je Segment: <AnzPixel> <R> <G> <B> <PixelID...>
 *
 * $segmente ist eine Liste aus array('ids' => array(...), 'rgb' => array(r,g,b)).
 * Rueckgabe: Liste von base64-Befehlen (a3-Pakete plus Anstossbefehl) oder null.
 */
function gv_pt_graffiti($bewegung, $geschw, $hg_intens, $hg_rgb, $segmente)
{
    $p = array(
        0x03,
        ((int) $bewegung) & 0xFF,
        max(0, min(0x64, (int) $geschw)),
        max(0, min(0x64, (int) $hg_intens)),
        max(0, min(255, (int) $hg_rgb[0])),
        max(0, min(255, (int) $hg_rgb[1])),
        max(0, min(255, (int) $hg_rgb[2])),
        count($segmente),
    );
    foreach ($segmente as $s) {
        $ids = array_values(array_map('intval', $s['ids']));
        $p[] = count($ids);
        $p[] = max(0, min(255, (int) $s['rgb'][0]));
        $p[] = max(0, min(255, (int) $s['rgb'][1]));
        $p[] = max(0, min(255, (int) $s['rgb'][2]));
        foreach ($ids as $id) {
            $p[] = $id & 0xFF;
        }
    }
    $pakete = gv_pt_multi($p);
    if ($pakete === null) {
        return null;
    }
    $pakete[] = gv_pt_anstoss();
    return $pakete;
}

/**
 * Segmentsteuerung, zweites Verfahren: Segmente als Bitmaske.
 *
 * Der Graffiti-Betrieb oben ist an der H6076-Stehlampe gemessen. Bei der
 * Lichterkette H70C4 funktioniert er NICHT - dort gibt es stattdessen zwei
 * kurze Einzelbefehle, die die Segmente ueber eine 16-Bit-Maske ansprechen:
 *
 *   Farbe:      33 05 15 01 R G B 00 00 00 00 00 ID1 ID2 00 00 00 00 00  XOR
 *   Intensitaet 33 05 15 02 Int ID1 ID2 00 .. 00                          XOR
 *
 * Die Maske ist kleinstwertiges Byte zuerst: Segment 1 ist 01 00, Segment 2
 * ist 02 00, Segment 9 ist 00 01, Segment 10 ist 00 02.
 *
 * ACHTUNG - anderer Beleggrad als beim Rest: fuer diese beiden Befehle steht
 * im Forumsbeitrag die Byte-Reihenfolge, aber KEINE fertig kodierte
 * Beispielzeichenkette. Der Selbsttest kann sie deshalb nur gegen die
 * Syntaxbeschreibung pruefen, nicht gegen eine Aufzeichnung. Ob die eigene
 * Leuchte dieses Verfahren versteht oder das Graffiti-Verfahren, sagt nur
 * ein Versuch.
 *
 * $segmente ist eine Liste aus array('nummern' => array(1,2,...),
 * 'rgb' => array(r,g,b)). Je Gruppe entsteht ein eigener Befehl.
 */
function gv_pt_segment_maske($segmente, $intensitaet = null)
{
    $out = array();
    foreach ($segmente as $s) {
        $maske = 0;
        foreach ($s['nummern'] as $n) {
            $n = (int) $n;
            if ($n < 1 || $n > 16) {
                return null;   // ausserhalb der 16 Bit: abweisen, nicht kappen
            }
            $maske |= 1 << ($n - 1);
        }
        $id1 = $maske & 0xFF;
        $id2 = ($maske >> 8) & 0xFF;
        $out[] = gv_pt_paket(array(
            0x33, 0x05, 0x15, 0x01,
            max(0, min(255, (int) $s['rgb'][0])),
            max(0, min(255, (int) $s['rgb'][1])),
            max(0, min(255, (int) $s['rgb'][2])),
            0, 0, 0, 0, 0,
            $id1, $id2,
        ));
        if ($intensitaet !== null) {
            $out[] = gv_pt_paket(array(
                0x33, 0x05, 0x15, 0x02,
                max(0, min(0x64, (int) $intensitaet)),
                $id1, $id2,
            ));
        }
    }
    foreach ($out as $p) {
        if ($p === null) {
            return null;
        }
    }
    return $out ? $out : null;
}

/** Die beiden Segmentverfahren, damit sie an einer Stelle stehen. */
function gv_segmentverfahren()
{
    return array(
        'graffiti' => 'GV_VERF.GRAFFITI',
        'maske'    => 'GV_VERF.MASKE',
    );
}

/**
 * Prozentbalken: die ersten n Pixel leuchten, der Rest bleibt dunkel.
 *
 * Genau die Befehlsfolge, die im Forumsbeitrag als Beispiel steht - alle
 * fuenfzehn Stufen sind im Selbsttest hinterlegt.
 */
function gv_pt_balken($prozent, $rgb, $pixel)
{
    $pixel = max(1, min(200, (int) $pixel));
    $prozent = max(0, min(100, (int) $prozent));
    $anzahl = (int) round($prozent * $pixel / 100);
    $segmente = array();
    if ($anzahl > 0) {
        $segmente[] = array('ids' => range(0, $anzahl - 1), 'rgb' => $rgb);
    }
    return gv_pt_graffiti(0x09, 0x00, 0x00, array(0, 0, 0), $segmente);
}

/**
 * Musikbetrieb: 33 05 0f <Art> <Empfindlichkeit>.
 *
 * ACHTUNG: Diese Form wurde an der H6076-Stehlampe gemessen. Andere Leuchten
 * benutzen 33 05 0c, 33 05 01 oder 33 05 13 - welche Form die eigene Leuchte
 * versteht, sagt nur ein Versuch. Deshalb ist die Kennung der Befehlsgruppe
 * einstellbar und nicht fest verdrahtet.
 */
function gv_pt_musik($gruppe, $art, $empfindlichkeit)
{
    $g = (int) $gruppe;
    if (!in_array($g, array(0x0f, 0x0c, 0x01, 0x13), true)) {
        return null;
    }
    return array(gv_pt_paket(array(0x33, 0x05, $g, ((int) $art) & 0xFF,
        max(0, min(0x64, (int) $empfindlichkeit)))));
}

/**
 * Die vier Befehlsgruppen des Musikbetriebs, mit ihrer Herkunft.
 *
 * Welche Form die eigene Leuchte versteht, sagt nur ein Versuch - deshalb
 * steht die Gruppe zur Wahl und ist nicht fest verdrahtet.
 */
function gv_musikgruppen()
{
    return array(
        0x0f => 'GV_MUSIK.G0F',
        0x0c => 'GV_MUSIK.G0C',
        0x01 => 'GV_MUSIK.G01',
        0x13 => 'GV_MUSIK.G13',
    );
}

/**
 * Szenenkatalog.
 *
 * Jede Zeile ist im Forumsbeitrag 446672 protokolliert - keine ist geraten
 * und keine ist aus einer aehnlichen Leuchte uebertragen. Beim Einlesen sind
 * alle 14 Eintraege nachgerechnet worden: jedes Paket ergibt genau 20 Bytes
 * und traegt die richtige XOR-Pruefsumme.
 *
 * Das Kuerzel vorne nennt die Leuchte, an der die Folge aufgezeichnet wurde.
 * Eine Szene der einen Leuchte kann bei einer anderen nichts oder etwas
 * anderes bewirken - Govee vergibt die Kennungen je Modellreihe.
 */
function gv_szenen()
{
    return array(
        'h70c4_sonnenaufgang' => array('sku' => 'H70C4', 'name' => 'GV_SZENE.SONNENAUFGANG', 'cmd' => array(
            'MwUEAAAAAAAAAAAAAAAAAAAAADI=')),
        'h70c4_sonnenuntergang' => array('sku' => 'H70C4', 'name' => 'GV_SZENE.SONNENUNTERGANG', 'cmd' => array(
            'MwUEAQAAAAAAAAAAAAAAAAAAADM=')),
        'h70c4_kerzenlicht' => array('sku' => 'H70C4', 'name' => 'GV_SZENE.KERZENLICHT', 'cmd' => array(
            'MwUECQAAAAAAAAAAAAAAAAAAADs=')),
        'h70c4_aurora' => array('sku' => 'H70C4', 'name' => 'GV_SZENE.AURORA', 'cmd' => array(
            'owABBQICIAAAAAECAZw+AQAAACY=', 'owED8jIDCP+qCP8VAAD/AwCAAKE=',
            'owIAAAApAAAAAwIBrhkB+gAAA8c=', 'owPtAAZk/ggAAACLAP8AAAAI/1o=',
            'o/8VAAAAEAD8AAD/AAAAAAAAAFo=', 'MwUEIjAAAAAAAAAAAAAAAAAAACA=')),
        'h70c4_weihnachten' => array('sku' => 'H70C4', 'name' => 'GV_SZENE.WEIHNACHTEN', 'cmd' => array(
            'owABBgICKQAAAA8AAf//AAAUFIM=', 'owEC/AUGAAAA/wAAAAAAAAAAAKA=',
            'owL/AAAAAAAA/BAA5QApAAAAD3E=', 'owMAAf//AAAUFAL8BQb/AAAAAKM=',
            'owQAAAAAAP8AAAAAAAAAAgD8ErQ=', 'o/8A5QAAAAAAAAAAAAAAAAAAALk=',
            'MwUELTAAAAAAAAAAAAAAAAAAAC8=')),
        'h70c4_schneien' => array('sku' => 'H70C4', 'name' => 'GV_SZENE.SCHNEIEN', 'cmd' => array(
            'owABCQIFHQAAAAIAAf//AIAUFDI=', 'owED5RQCB1H/B+v/AACAAACAAOg=',
            'owIaAAIyGQIB/wADzgYQAIAUASA=', 'owP///8AAIAAAIAAGgACPAMCAXs=',
            'owT/AAPMAgIAjhQB////AACAAHM=', 'owUAgAAaAAIyAgIB/wAD0QwLACc=',
            'owaAFAH///8AAIAAAIAAGgACPOs=', 'owcFAgH/AAPTCgYAgBQB////AOs=',
            'o/8AgAAAgAAAAAAAAAAAAAAAAFw=', 'MwUEMjIAAAAAAAAAAAAAAAAAADI=')),
        'h70c4_sternenhimmel' => array('sku' => 'H70C4', 'name' => 'GV_SZENE.STERNENHIMMEL', 'cmd' => array(
            'owABDAIFKQAAAAECAU0zAn8BAYE=', 'owGDNAEGAAD/iwD/AAD/AP//AGY=',
            'owIA/4sA/wAA1wAAHQAgAAJ4GaM=', 'owMAAf8AA8wDAwM0AQMA//8AAKQ=',
            'owT//wAABAD/AACAACk1AAABAME=', 'owUDsgACyQH/gAAAyQcBAAAAAG0=',
            'owYBMgMAAQIAAAD///8WAP8SAJI=', 'owf8ACkyAAABAAOyAALKAf+YAF0=',
            'owgAywcBAAAAAAGPAwABAgAAAOg=', 'own///8UAP8QAPsAJiQAAAEAA1U=',
            'owr/AALKAf//AADKBwEAAAAAAVI=', 'o/8jAwABAf/McQQA9gAA/gAAADI=',
            'MwUEJDAAAAAAAAAAAAAAAAAAACY=')),
        'h70c4_feuer' => array('sku' => 'H70C4', 'name' => 'GV_SZENE.FEUER', 'cmd' => array(
            'owABCQIFGkMAAAECAcxlA4AUFN0=', 'owEC4woB/zkHFwD8EwD8ABokALM=',
            'owIAAQIBzGYBgBQUAoAUAf9HB6A=', 'owMXAP8AAIAAHQAAAAECAaoEA3o=',
            'owTaCgoA5RQC/wAA/0AHAACAAEk=', 'owUAgAAaJAAAAQIBy2YDgBQUAjY=',
            'owaAFAH/FwcVAP8AAIAAHQACjCY=', 'owcZAAFcNgPoAwMA9BQC/xwH/8Q=',
            'o/9ABwAAgAAAgAAAAAAAAAAAABs=', 'MwUEKjAAAAAAAAAAAAAAAAAAACg=')),
        'h70c4_abendrot' => array('sku' => 'H70C4', 'name' => 'GV_SZENE.ABENDROT', 'cmd' => array(
            'owABBwIDJgAAAAQCAYdcAwAUFF0=', 'owEDABQF/yoH/4RU/3QP/4lh/yE=',
            'owIgBwAAgAAAgAAdMgAAAgIB918=', 'owNMA3cyMgPcMgL/XiXrKf8XANk=',
            'owT8AAAAAB01AAACAgH4TQOEMnI=', 'owUyA9wyAv9eJeYX/hUA/AAAABk=',
            'o/8AAAAAAAAAAAAAAAAAAAAAAFw=', 'MwUEKzAAAAAAAAAAAAAAAAAAACk=')),
        'h70c4_milchstrasse' => array('sku' => 'H70C4', 'name' => 'GV_SZENE.MILCHSTRASSE', 'cmd' => array(
            'owABCAIEJmAAAAUCAZIAAgAUFHw=', 'owED5RQFB0n/CP8P/38A/wAAi+g=',
            'owIA/xAA/AAAgAAaAAAAAQIB/9U=', 'owNeAQAUFAAAFAEAABkAAIAAAHM=',
            'owSAACZkAAAFAgGSAAIAFBQD5RU=', 'owUUBQdJ/wj/D/9/AP8AAIsA//U=',
            'owYEAPcQAPwAGgACBQMAAUwAA+o=', 'o//GFBQAABQBlpaWAACAAACAABk=',
            'MwUEazAAAAAAAAAAAAAAAAAAAGk=')),
        'h70c4_himmel' => array('sku' => 'H70C4', 'name' => 'GV_SZENE.HIMMEL', 'cmd' => array(
            'owABBwIDKQAAAAQAAczMAIAUFAg=', 'owEDTxQGAP//Bk7+////Bj7+AHM=',
            'owL//wD/yAAAgAAAgAAdMQEADLc=', 'owMCAZUAA8kUFAItFAL//////zo=',
            'owT/FQD5EADqAB2BAgMCAgH/AC0=', 'owUDzBRkAi0UAv///////wEA9NU=',
            'o/8AAIAAAAAAAAAAAAAAAAAAANw=', 'MwUEbzAAAAAAAAAAAAAAAAAAAG0=')),
        'h70c4_musik_energie' => array('sku' => 'H70C4', 'name' => 'GV_SZENE.MUSIK_ENERGIE', 'cmd' => array(
            'MwUTBWMB/wAAAAAAAAAAAAAAAL0=')),
        'h6076_aurora' => array('sku' => 'H6076', 'name' => 'GV_SZENE.AURORA', 'cmd' => array(
            'owABBQICIAAAAAECAf8yAQAAAEk=', 'owEA+jIDAP8AAP//qv8AAwCAAEA=',
            'owIAAAAjAAAAAwIB/xkD+gAAAp8=', 'owP6AAR//wD//wCg//8A//8UAWs=',
            'o//vAAD/AAAAAAAAAAAAAAAAAEw=', 'MwUE0CsAAAAAAAAAAAAAAAAAAMk=')),
        'rgbic_aurora' => array('sku' => 'RGBIC', 'name' => 'GV_SZENE.AURORA', 'cmd' => array(
            'owABCQIEI0AAAAECAf8ZA8IKA+I=', 'owEC5jIED/8ICwf/B/j//wbpAGs=',
            'owIC+AEAgAAjQgAAAQAB/xgDu+Q=', 'owMKA4LnMgT/03LLhf8NS/9S/wE=',
            'owSZEgHNAAPkACNEAAABAAH/GIc=', 'owUDuwoDAuUyBAsH/w//CP8G6d0=',
            'owYH+P8QAcwBAIAAJkYAAAEAAZk=', 'owf/GAO7CgMC5TIFB/j/Cwf//y4=',
            'o/8G6Q//CNz/ERIB3QEAgAAAADY=', 'MwUE8QgAAAAAAAAAAAAAAAAAAMs=')),
    );
}

/**
 * Die selbst hinterlegten Szenen.
 *
 * Der mitgelieferte Katalog stammt von drei Modellreihen; Govee vergibt die
 * Kennungen je Reihe, bei einer vierten bewirken sie nichts oder etwas
 * anderes. Wer die Befehlsfolge seiner eigenen Leuchte kennt, hinterlegt sie
 * hier - geprueft wird sie mit derselben Funktion wie jede von aussen
 * hereinkommende Liste: 20 Byte je Paket und die richtige XOR-Pruefsumme.
 * Was nicht besteht, wird uebergangen und im Reiter Test benannt, nicht
 * stillschweigend zurechtgebogen.
 *
 * Rueckgabe: array(schluessel => array(sku, name, cmd)) - 'name' ist hier
 * bereits Klartext, kein Sprachschluessel.
 */
function gv_szenen_eigen($cfg = null)
{
    if ($cfg === null) {
        $cfg = gv_config();
    }
    $out = array();
    foreach ((array) (isset($cfg['szenen']) ? $cfg['szenen'] : array()) as $s) {
        if (!is_array($s)) {
            continue;
        }
        $schluessel = preg_replace('/[^a-z0-9_]/', '', strtolower((string)
            (isset($s['schluessel']) ? $s['schluessel'] : '')));
        $cmd = isset($s['cmd']) ? (array) $s['cmd'] : array();
        if ($schluessel === '' || !$cmd) {
            continue;
        }
        list($geprueft, $meldung) = gv_pt_pruefen($cmd);
        if ($geprueft === null) {
            continue;   // gemeldet wird das im Reiter Test, nicht hier
        }
        $out['eigen_' . $schluessel] = array(
            'sku'  => trim((string) (isset($s['sku']) ? $s['sku'] : '')),
            'name' => trim((string) (isset($s['name']) ? $s['name'] : '')) !== ''
                      ? trim((string) $s['name']) : $schluessel,
            'cmd'  => $geprueft,
            'eigen' => 1,
        );
    }
    return $out;
}

/**
 * Aufgezeichneter Katalog UND eigene Szenen.
 *
 * Alles, was eine Szene AUSFUEHRT oder ANBIETET, nimmt diese Funktion.
 * gv_szenen() bleibt dem Selbsttest vorbehalten: der misst den Nachbau gegen
 * die aufgezeichneten Sollwerte, und Eingaben des Anwenders haben darin
 * nichts zu suchen.
 */
function gv_szenen_alle($cfg = null)
{
    return array_merge(gv_szenen(), gv_szenen_eigen($cfg));
}

/** Der Anzeigename einer Szene - der Katalog traegt Sprachschluessel, die
 *  eigenen Szenen tragen Klartext. */
function gv_szene_name($szene)
{
    $n = isset($szene['name']) ? (string) $szene['name'] : '';
    return !empty($szene['eigen']) ? $n : gv_t($n);
}

/** Die ptReal-Nachricht aus einer Liste base64-kodierter Befehle. */
function gv_pt_nachricht($cmds)
{
    return gv_msg('ptReal', array('command' => array_values($cmds)));
}

/**
 * Eine base64-Liste pruefen, wie sie ueber den Endpunkt hereinkommen kann.
 * Jeder Eintrag muss genau 20 Bytes ergeben und die richtige Pruefsumme
 * tragen. Was nicht passt, wird abgewiesen und gemeldet - nicht
 * zurechtgebogen und nicht stillschweigend weitergereicht.
 *
 * Rueckgabe: array(Liste|null, Meldung)
 */
function gv_pt_pruefen($cmds)
{
    $out = array();
    if (count($cmds) < 1 || count($cmds) > 30) {
        return array(null, 'Erlaubt sind 1 bis 30 Befehle, angekommen sind ' . count($cmds) . '.');
    }
    foreach ($cmds as $i => $c) {
        $c = trim((string) $c);
        if (!preg_match('#^[A-Za-z0-9+/]{27}=$#', $c)) {
            return array(null, 'Befehl ' . ($i + 1) . ' ist keine 20-Byte-Base64-Zeichenkette.');
        }
        $roh = base64_decode($c, true);
        if ($roh === false || strlen($roh) !== 20) {
            return array(null, 'Befehl ' . ($i + 1) . ' laesst sich nicht dekodieren.');
        }
        $x = 0;
        for ($k = 0; $k < 19; $k++) {
            $x ^= ord($roh[$k]);
        }
        if ($x !== ord($roh[19])) {
            return array(null, sprintf('Befehl %d traegt die Pruefsumme %02x, richtig waere %02x.',
                $i + 1, ord($roh[19]), $x));
        }
        $out[] = $c;
    }
    return array($out, '');
}

/**
 * Die Faelle des Selbsttests: Sollwerte aus dem Forumsbeitrag 446672.
 *
 * Jede Zeile ist array(Bezeichnung, erzeugte Liste, Sollliste). Wer den
 * Nachbau aendert, sieht hier sofort, ob er noch dasselbe erzeugt wie die
 * Govee-App. Ein Nachbau, der nur "laeuft", ist nicht geprueft.
 */
function gv_selbsttest_faelle()
{
    $f = array();

    $f[] = array('ptReal Ein', gv_pt_schalten(1), array('MwEBAAAAAAAAAAAAAAAAAAAAADM='));
    $f[] = array('ptReal Aus', gv_pt_schalten(0), array('MwEAAAAAAAAAAAAAAAAAAAAAADI='));
    $f[] = array('Anstoss Graffiti', array(gv_pt_anstoss()), array('MwUKIAMAAAAAAAAAAAAAAAAAAB8='));
    $f[] = array('Szene 0 (Sonnenaufgang)', gv_pt_szene_einfach(0), array('MwUEAAAAAAAAAAAAAAAAAAAAADI='));
    $f[] = array('Szene 1 (Sonnenuntergang)', gv_pt_szene_einfach(1), array('MwUEAQAAAAAAAAAAAAAAAAAAADM='));
    $f[] = array('Szene 9 (Kerzenlicht)', gv_pt_szene_einfach(9), array('MwUECQAAAAAAAAAAAAAAAAAAADs='));
    $f[] = array('Helligkeit 100 %', gv_pt_helligkeit(100), array('MwRkAAAAAAAAAAAAAAAAAAAAAFM='));

    /* Die fuenfzehn Stufen des Prozentbalkens, 14 Pixel, Gelb 64 64 00.
     * Der Sollwert ist die Befehlsfolge, die im Forumsbeitrag Stufe fuer
     * Stufe abgedruckt ist. */
    $balken = array(
        0  => array('owABAgMJAAAAAAAAAAAAAAAAAKo=', 'o/8AAAAAAAAAAAAAAAAAAAAAAFw='),
        1  => array('owABAgMJAAAAAAABAWRkAAAAAKo=', 'o/8AAAAAAAAAAAAAAAAAAAAAAFw='),
        2  => array('owABAgMJAAAAAAABAmRkAAABAKg=', 'o/8AAAAAAAAAAAAAAAAAAAAAAFw='),
        3  => array('owABAgMJAAAAAAABA2RkAAABAqs=', 'o/8AAAAAAAAAAAAAAAAAAAAAAFw='),
        4  => array('owABAgMJAAAAAAABBGRkAAABAqw=', 'o/8DAAAAAAAAAAAAAAAAAAAAAF8='),
        5  => array('owABAgMJAAAAAAABBWRkAAABAq0=', 'o/8DBAAAAAAAAAAAAAAAAAAAAFs='),
        6  => array('owABAgMJAAAAAAABBmRkAAABAq4=', 'o/8DBAUAAAAAAAAAAAAAAAAAAF4='),
        7  => array('owABAgMJAAAAAAABB2RkAAABAq8=', 'o/8DBAUGAAAAAAAAAAAAAAAAAFg='),
        8  => array('owABAgMJAAAAAAABCGRkAAABAqA=', 'o/8DBAUGBwAAAAAAAAAAAAAAAF8='),
        9  => array('owABAgMJAAAAAAABCWRkAAABAqE=', 'o/8DBAUGBwgAAAAAAAAAAAAAAFc='),
        10 => array('owABAgMJAAAAAAABCmRkAAABAqI=', 'o/8DBAUGBwgJAAAAAAAAAAAAAF4='),
        11 => array('owABAgMJAAAAAAABC2RkAAABAqM=', 'o/8DBAUGBwgJCgAAAAAAAAAAAFQ='),
        12 => array('owABAgMJAAAAAAABDGRkAAABAqQ=', 'o/8DBAUGBwgJCgsAAAAAAAAAAF8='),
        13 => array('owABAgMJAAAAAAABDWRkAAABAqU=', 'o/8DBAUGBwgJCgsMAAAAAAAAAFM='),
        14 => array('owABAgMJAAAAAAABDmRkAAABAqY=', 'o/8DBAUGBwgJCgsMDQAAAAAAAF4='),
    );
    $anstoss = gv_pt_anstoss();
    foreach ($balken as $n => $soll) {
        /* Der Balken rechnet in Prozent; hier wird die Stufe direkt gesetzt,
         * damit der Vergleich nicht an einer Rundung haengt. */
        $segmente = $n > 0 ? array(array('ids' => range(0, $n - 1), 'rgb' => array(0x64, 0x64, 0x00)))
                           : array();
        $f[] = array('Balken ' . $n . ' von 14 Pixeln',
            gv_pt_graffiti(0x09, 0x00, 0x00, array(0, 0, 0), $segmente),
            array($soll[0], $soll[1], $anstoss));
    }

    /* Das Segmentbeispiel aus dem Forumsbeitrag:
     * Pixel 1 rot, Pixel 5 gruen, Pixel 10 blau, Pixel 11 und 12 gelb. */
    $f[] = array('Segmente 1 rot, 5 gruen, 10 blau, 11+12 gelb',
        gv_pt_graffiti(0x09, 0x00, 0x01, array(0, 0, 0), array(
            array('ids' => array(0),      'rgb' => array(0xff, 0x00, 0x00)),
            array('ids' => array(4),      'rgb' => array(0x00, 0xff, 0x00)),
            array('ids' => array(9),      'rgb' => array(0x00, 0x00, 0xff)),
            array('ids' => array(10, 11), 'rgb' => array(0x64, 0x64, 0x00)),
        )),
        array('owABAgMJAAEAAAAEAf8AAAABAFA=', 'o///AAQBAAD/CQJkZAAKCwAAAFM=', $anstoss));

    /* Das zweite Segmentverfahren (Bitmaske, H70C4).
     *
     * Hier ist der Beleggrad ein anderer, und das gehoert dazugesagt: fuer
     * diese Befehle steht im Forumsbeitrag die Byte-Reihenfolge, aber keine
     * fertig kodierte Beispielzeichenkette. Der Sollwert unten ist deshalb
     * aus der Syntaxbeschreibung von Hand aufgeschrieben und hier kodiert -
     * geprueft wird damit, dass der Nachbau genau diese Bytes erzeugt, nicht,
     * dass eine Leuchte sie schon einmal angenommen hat.
     *
     * Segment 1 und 3 rot: Maske 0000 0101 = 05 00
     *   33 05 15 01 ff 00 00 00 00 00 00 00 05 00 00 00 00 00 00  XOR
     * Segment 9 und 10, Intensitaet 50 von 100 (0x32): Maske 00 03
     *   33 05 15 02 32 00 03 00 .. 00                              XOR
     */
    $f[] = array('Segmentmaske: 1 und 3 rot (Syntax, nicht aufgezeichnet)',
        gv_pt_segment_maske(array(array('nummern' => array(1, 3), 'rgb' => array(0xff, 0, 0)))),
        array(gv_pt_paket(array(0x33, 0x05, 0x15, 0x01, 0xff, 0x00, 0x00,
                                0, 0, 0, 0, 0, 0x05, 0x00))));
    $f[] = array('Segmentmaske: 9 und 10 rot, Intensitaet 50 (Syntax, nicht aufgezeichnet)',
        gv_pt_segment_maske(array(array('nummern' => array(9, 10), 'rgb' => array(0xff, 0, 0))), 0x32),
        array(gv_pt_paket(array(0x33, 0x05, 0x15, 0x01, 0xff, 0x00, 0x00,
                                0, 0, 0, 0, 0, 0x00, 0x03)),
              gv_pt_paket(array(0x33, 0x05, 0x15, 0x02, 0x32, 0x00, 0x03))));

    return $f;
}

/** Rueckgabe: array(Anzahl, Fehlschlaege, Textausgabe). */
function gv_selbsttest()
{
    $zeilen = array();
    $fehl = 0;
    $faelle = gv_selbsttest_faelle();
    foreach ($faelle as $fall) {
        list($name, $ist, $soll) = $fall;
        $ist = is_array($ist) ? $ist : array();
        $ok = ($ist === $soll);
        if (!$ok) {
            $fehl++;
        }
        $zeilen[] = ($ok ? '[ OK ] ' : '[FEHL] ') . $name;
        if (!$ok) {
            $zeilen[] = '       erzeugt : ' . implode(' , ', $ist);
            $zeilen[] = '       erwartet: ' . implode(' , ', $soll);
        }
    }

    /* Zweite Ebene: der Szenenkatalog. Jedes Paket muss 20 Bytes ergeben und
     * die richtige Pruefsumme tragen - so faellt eine beim Abschreiben
     * verstuemmelte Zeile auf, bevor sie an eine Leuchte geht. */
    foreach (gv_szenen() as $schluessel => $szene) {
        list($geprueft, $meldung) = gv_pt_pruefen($szene['cmd']);
        $ok = ($geprueft !== null);
        if (!$ok) {
            $fehl++;
        }
        $zeilen[] = ($ok ? '[ OK ] ' : '[FEHL] ') . 'Szenenkatalog ' . $schluessel
                  . ' (' . count($szene['cmd']) . ' Pakete)' . ($ok ? '' : ' - ' . $meldung);
    }

    /* Dritte Ebene (0.9.34): die Zuordnungstabelle der Befehlsbruecke. */
    list($gv_zok, $gv_ztext) = gv_selbsttest_zuordnung();
    if (!$gv_zok) {
        $fehl++;
    }
    $zeilen[] = ($gv_zok ? '[ OK ] ' : '[FEHL] ') . 'befehle_zuordnung: ' . $gv_ztext;

    /* Vierte Ebene (0.9.40): die Entschluesselung der Lichtsteuerungs-Farbe (loxfarbe), jeder Fall zaehlt einzeln. */
    list($gv_lfn, $gv_lff, $gv_lfl) = gv_loxfarbe_selbsttest();
    $fehl += $gv_lff;
    $zeilen[] = ($gv_lff === 0 ? '[ OK ] ' : '[FEHL] ') . 'loxfarbe: ' . ($gv_lfn - $gv_lff) . ' von ' . $gv_lfn
              . ' Faellen wie erwartet' . ($gv_lff ? ' - abweichend: ' . implode('; ', $gv_lfl) : '');

    $anzahl = count($faelle) + count(gv_szenen()) + 1 + $gv_lfn;
    array_unshift($zeilen, sprintf('%d Faelle geprueft, %d Fehlschlaege.', $anzahl, $fehl), '');
    return array($anzahl, $fehl, implode("\n", $zeilen));
}

/* ==================================================================
 * Cloud - die offizielle Entwicklerschnittstelle
 *
 * Nur fuer Geraete, die kein LAN Control koennen. Sie hat eine Anfragegrenze
 * (Geraeteliste 30/min je Konto, Zustand 30/min je Geraet, Steuerung 2/s je
 * Geraet); der Dienst haelt sich mit dem Takt 'cloud_takt' darunter.
 * ================================================================== */

/**
 * Rueckgabe: array(Feld|null, Meldung).
 * Kommt HTML statt JSON zurueck, hat ein Gateway geantwortet und nicht die
 * Schnittstelle - das gehoert in die Meldung, sonst sucht man den Fehler beim
 * Schluessel, der laengst stimmt.
 */
/**
 * Bis wann die Cloud gesperrt ist. 0 = frei.
 *
 * Die Sperre liegt im Datenverzeichnis, nicht in der Konfiguration: der
 * unangemeldete Endpunkt darf nichts schreiben, und geaendert wird sie nur
 * vom Dienst.
 */
function gv_cloud_sperre_lesen()
{
    $z = gv_json_lesen(gv_paths()['datadir'] . '/cloud_sperre.json');
    return isset($z['bis']) ? (int) $z['bis'] : 0;
}

function gv_cloud_sperre_setzen($sekunden, $grund = '')
{
    return gv_json_schreiben(gv_paths()['datadir'] . '/cloud_sperre.json', array(
        'bis'   => time() + max(1, (int) $sekunden),
        'grund' => (string) $grund,
        'ts'    => time(),
    ));
}

/**
 * Retry-After nach RFC 7231 lesen: entweder eine Sekundenzahl oder ein
 * Zeitpunkt. Fehlt die Kopfzeile, wird grob gewartet - und diese Zahl ist
 * NICHT gemessen, sondern gewaehlt; das steht hier, weil es sonst niemand
 * unterscheiden koennte.
 */
function gv_retry_after($wert)
{
    $wert = trim((string) $wert);
    if ($wert === '') {
        return 300;   // nicht gemessen, gewaehlt
    }
    if (preg_match('/^[0-9]+$/', $wert)) {
        return max(1, min(86400, (int) $wert));
    }
    $t = strtotime($wert);
    if ($t !== false && $t > time()) {
        return min(86400, $t - time());
    }
    return 300;       // nicht gemessen, gewaehlt
}

function gv_cloud_anfrage($pfad, $daten = null)
{
    $g = gv_geheim();
    $key = trim((string) $g['cloud_key']);
    if ($key === '') {
        return array(null, 'Es ist kein Govee-API-Schluessel hinterlegt (Reiter Einstellungen).');
    }
    if (!function_exists('curl_init')) {
        return array(null, 'Die PHP-Erweiterung curl fehlt - ohne sie ist die Cloud nicht erreichbar.');
    }
    /* Ein Kontingent wird abgewartet, nicht ignoriert. Wer im gleichen Takt
     * weiter anklopft, verlaengert die Sperre. */
    $sperre = gv_cloud_sperre_lesen();
    if ($sperre > time()) {
        return array(null, 'GESPERRT: Die Cloud hat die Anfragegrenze gemeldet. '
            . 'Bis ' . date('H:i:s', $sperre) . ' wird nicht abgerufen ('
            . ($sperre - time()) . ' s).');
    }
    /* Kam eben keine Verbindung zustande, wird 5 s lang nicht neu angeklopft: Der Dienst fragt und schaltet die
     * Cloud-Leuchten nacheinander, und jeder Versuch dauert bis zu 8 s. So lange laegen auch LAN-Abruf und Warteschlange. */
    static $ohne_netz = null;
    if ($ohne_netz !== null && hrtime(true) - $ohne_netz[0] < 5 * 1000000000) {
        return array(null, $ohne_netz[1]);
    }
    $ohne_netz = null;
    $ch = curl_init(GV_CLOUD . $pfad);
    $kopf = array(
        'Govee-API-Key: ' . $key,
        'Content-Type: application/json',
        'Accept: application/json',
        'Accept-Language: de-DE,de;q=0.9,en;q=0.8',
        'Accept-Encoding: gzip, deflate',
        'User-Agent: LoxBerry-Govee-Plugin/' . (gv_fassung() !== '' ? gv_fassung() : 'unbekannt'),
    );
    curl_setopt($ch, CURLOPT_HTTPHEADER, $kopf);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_ENCODING, '');
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 8);
    $gv_kopfzeilen = array();
    curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($unused, $zeile) use (&$gv_kopfzeilen) {
        $teile = explode(':', $zeile, 2);
        if (count($teile) === 2) {
            $gv_kopfzeilen[strtolower(trim($teile[0]))] = trim($teile[1]);
        }
        return strlen($zeile);
    });
    if ($daten !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($daten));
    }
    $antwort = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlfehler = curl_error($ch);
    $verbunden = (float) curl_getinfo($ch, CURLINFO_APPCONNECT_TIME) > 0;   // 0: Verbindung oder TLS kam nicht zustande
    uhr_merken(gv_paths()['datadir'], uhr_aus_koepfen($gv_kopfzeilen),
        (int) round(1000 * (float) curl_getinfo($ch, CURLINFO_TOTAL_TIME)), (string) parse_url(GV_CLOUD, PHP_URL_HOST));   // Uhrmodul (Frage 95)
    if (PHP_VERSION_ID < 80000) { curl_close($ch); }

    if ($antwort === false) {
        $meldung = 'Die Cloud war nicht erreichbar: ' . $curlfehler;
        /* Bleibt bei stehender Verbindung nur die Antwort aus, kann es an der einen Leuchte liegen: die anderen weiter fragen. */
        if (!$verbunden) {
            $ohne_netz = array(hrtime(true), $meldung);
        }
        return array(null, $meldung);
    }
    if ($code === 429) {
        $warten = gv_retry_after(isset($gv_kopfzeilen['retry-after']) ? $gv_kopfzeilen['retry-after'] : '');
        gv_cloud_sperre_setzen($warten, 'HTTP 429');
        return array(null, 'Die Cloud hat die Anfragegrenze gemeldet (HTTP 429). '
            . 'Bis ' . date('H:i:s', time() + $warten) . ' wird nicht mehr abgerufen ('
            . $warten . ' s'
            . (isset($gv_kopfzeilen['retry-after']) ? ', aus Retry-After' : ', nicht gemessen')
            . '). Den Cloud-Takt im Reiter Einstellungen hoeher setzen.');
    }
    if ($code === 401 || $code === 403) {
        return array(null, 'Die Cloud weist den API-Schluessel ab (HTTP ' . $code . ').');
    }
    $j = json_decode($antwort, true);
    if (!is_array($j)) {
        $anfang = ltrim(substr((string) $antwort, 0, 40));
        if ($anfang !== '' && $anfang[0] === '<') {
            return array(null, 'Es kam HTML statt JSON zurueck (HTTP ' . $code . '). '
                . 'Geantwortet hat ein Gateway oder ein Anmeldeportal, nicht die Govee-Schnittstelle.');
        }
        return array(null, 'Die Antwort war kein JSON (HTTP ' . $code . '): ' . substr((string) $antwort, 0, 120));
    }
    if ($code !== 200) {
        return array(null, 'Die Cloud meldet HTTP ' . $code . ': '
            . (isset($j['message']) ? (string) $j['message'] : substr((string) $antwort, 0, 120)));
    }
    return array($j, '');
}

function gv_cloud_geraete()
{
    return gv_cloud_anfrage('/router/api/v1/user/devices');
}

function gv_cloud_zustand($sku, $device)
{
    return gv_cloud_anfrage('/router/api/v1/device/state', array(
        'requestId' => bin2hex(random_bytes(8)),
        'payload'   => array('sku' => $sku, 'device' => $device),
    ));
}

/**
 * Uebersetzt einen Befehl in den Cloud-Befehl: array(array(typ, instanz, wert), '') oder array(null, Meldung).
 * Der Dienst sendet, was hier herauskommt, und der Trockenlauf im Reiter Test zeigt es.
 */
function gv_cloud_auftrag($aktion, $b)
{
    $typ = '';
    $instanz = '';
    $wert = 0;
    if ($aktion === 'ein' || $aktion === 'aus') {
        $typ = 'devices.capabilities.on_off';
        $instanz = 'powerSwitch';
        $wert = ($aktion === 'ein') ? 1 : 0;
    } elseif ($aktion === 'hell' && isset($b['wert']) && (int) $b['wert'] <= 0) {
        /* Helligkeit 0 heisst auch ueber die Cloud "aus" (U9), wie auf dem
         * LAN-Weg (gv_nachricht_bauen). Bis 0.9.22 wurde daraus 1 %, obwohl
         * die Vorlage "0 schaltet aus" zusagt. */
        $typ = 'devices.capabilities.on_off';
        $instanz = 'powerSwitch';
        $wert = 0;
    } elseif ($aktion === 'hell' && isset($b['wert'])) {
        $typ = 'devices.capabilities.range';
        $instanz = 'brightness';
        $wert = max(1, min(100, (int) $b['wert']));
    } elseif ($aktion === 'kelvin' && isset($b['wert'])) {
        $typ = 'devices.capabilities.color_setting';
        $instanz = 'colorTemperatureK';
        $wert = (int) $b['wert'];
    } elseif ($aktion === 'farbe' && isset($b['r'], $b['g'], $b['b'])) {
        $typ = 'devices.capabilities.color_setting';
        $instanz = 'colorRgb';
        $wert = (((int) $b['r']) << 16) + (((int) $b['g']) << 8) + ((int) $b['b']);
    } elseif ($aktion === 'farbe' && isset($b['wert'])) {
        /* Farbe als eine Zahl (r*65536 + g*256 + b), wie sie der Baustein
         * "Farbe als Zahl" der Vorlage "ueber LoxBerry" schickt - dieselbe
         * Form, die colorRgb erwartet. Bis 0.9.22 lehnte der Cloud-Weg sie ab
         * (Pruefung 29.09.2026), der Baustein wirkte nie. */
        $typ = 'devices.capabilities.color_setting';
        $instanz = 'colorRgb';
        $wert = max(0, min(16777215, (int) $b['wert']));
    } else {
        return array(null, 'Ueber die Cloud sind nur ein, aus, hell, kelvin und farbe moeglich. '
            . 'Szenen und Segmente brauchen den LAN-Weg.');
    }
    return array(array($typ, $instanz, $wert), '');
}

function gv_cloud_schalten($sku, $device, $typ, $instanz, $wert)
{
    return gv_cloud_anfrage('/router/api/v1/device/control', array(
        'requestId' => bin2hex(random_bytes(8)),
        'payload'   => array(
            'sku'        => $sku,
            'device'     => $device,
            'capability' => array('type' => $typ, 'instance' => $instanz, 'value' => $wert),
        ),
    ));
}

/* ==================================================================
 * MQTT-Gateway des LoxBerry
 *
 * Das Gateway ist seit LoxBerry 3 Bestandteil des Systems, kein Plugin.
 * Mqtt.Brokerhost ist ab Werk auf 'localhost' gesetzt - eine Pruefung darauf
 * beantwortet also NICHT die Frage, ob Nachrichten ankommen koennen.
 * Massgeblich ist Gatewayautostart.
 * ================================================================== */

/**
 * Einen Wert fuer den UDP-Eingang des MQTT-Gateways unschaedlich machen.
 *
 * Das Gateway liest ZEILENWEISE. Ein Zeilenumbruch im Wert - aus einer
 * Fehlermeldung des Betriebssystems, einem Geraetenamen oder der Ausgabe
 * eines Systembefehls - zerlegt die Uebertragung, und aus den Bruchstuecken
 * bildet das Gateway erfundene Themen. Ein Tabulator schadet ebenso, weil
 * Leerzeichen Thema und Wert trennt.
 */
function gv_mqtt_wert_saeubern($v)
{
    $wert = str_replace(array("\r\n", "\r", "\n", "\t"), ' ', (string) $v);
    return trim(preg_replace('/ {2,}/', ' ', $wert));
}

function gv_mqtt_zustand()
{
    $p = gv_paths();
    $leer = array('gefunden' => 0, 'autostart' => 0, 'fassung' => 0, 'udpport' => 0, 'broker' => '',
                  'brokerport' => '', 'lokal' => 0);
    if ($p['home'] === '') {
        return $leer;
    }
    $gen = gv_json_lesen($p['home'] . '/config/system/general.json');
    $m = array();
    if (isset($gen['Mqtt']) && is_array($gen['Mqtt'])) {
        $m = $gen['Mqtt'];
    } elseif (isset($gen['mqtt']) && is_array($gen['mqtt'])) {
        $m = $gen['mqtt'];
    }
    if (!$m) {
        return $leer;
    }
    $hol = function ($gross, $klein) use ($m) {
        if (isset($m[$gross])) {
            return $m[$gross];
        }
        return isset($m[$klein]) ? $m[$klein] : '';
    };
    return array(
        'gefunden'   => 1,
        'autostart'  => gesund_autostart($hol('Gatewayautostart', 'gatewayautostart')) ? 1 : 0,
        /* Die FASSUNG des MQTT-Gateways, ab Werk 1. Sie entscheidet, was der
         * Anwender eintragen muss: unter V1 jedes Thema von Hand, ab V2
         * erscheint die Themengruppe von selbst in den Subscriptions.
         * 0 heisst "nicht feststellbar" - dann wird nichts behauptet,
         * sondern es werden beide Faelle genannt. */
        'fassung'    => (int) $hol('Gatewayversion', 'gatewayversion'),
        'udpport'    => (int) $hol('Udpinport', 'udpinport'),
        'broker'     => (string) $hol('Brokerhost', 'brokerhost'),
        'brokerport' => (string) $hol('Brokerport', 'brokerport'),
        'lokal'      => in_array((string) $hol('Uselocalbroker', 'uselocalbroker'), array('1', 'true'), true) ? 1 : 0,
    );
}

/**
 * Der Hinweis zum MQTT-Abo - in der Fassung, die zum GATEWAY passt.
 *
 * Bis hierher stand an den Ausgabestellen unbedingt "Ohne diesen Eintrag
 * kommt am Miniserver nichts an". Das gilt fuer Gateway V1, wo jedes Thema
 * von Hand einzutragen ist. Ab V2 erscheint die Themengruppe von selbst in
 * den Subscriptions - der Satz schickte jeden V2-Anwender zu einem
 * Eingabeplatz, den es nicht gibt.
 *
 * Drei Ausgaenge, nicht zwei: ist die Fassung nicht feststellbar, werden
 * BEIDE Faelle genannt statt einer behauptet.
 */
function gv_abo_text()
{
    $m = gv_mqtt_zustand();
    $f = isset($m['fassung']) ? (int) $m['fassung'] : 0;
    if ($f <= 0) {
        return gv_t('MQTT.ABO_UNBEKANNT');
    }
    $gemessen = ' <span class="sm-mono">'
              . sprintf(gv_t('MQTT.ABO_GEMESSEN'), $f) . '</span>';
    if ($f >= 2) {
        return gv_t('MQTT.ABO_V2') . $gemessen;
    }
    /* Gateway V1: seit 0.9.30 bringt das Plugin die Abo-Datei mit (E16). */
    list(, $da) = gv_abo_datei();
    return gv_t($da ? 'MQTT.ABO_V1_DATEI' : 'MQTT.ABO_WARNUNG') . $gemessen;
}


/**
 * Werte ueber den UDP-Eingang des Gateways veroeffentlichen. Bewusst nicht
 * mit einem eigenen MQTT-Client: so muss das Plugin ueberhaupt keine
 * Broker-Zugangsdaten kennen. Das Gateway hat sie ohnehin.
 */
function gv_mqtt_senden(array $paare, $praefix, array $leeren = array())
{
    $z = gv_mqtt_zustand();
    if (!$z['udpport']) {
        gv_log_gebremst('mqtt_kein_port',
            'MQTT: kein UDP-Eingangsport in der general.json gefunden - nichts gesendet.');
        return false;
    }
    if (!$z['autostart']) {
        gv_log_gebremst('mqtt_aus', 'MQTT: das Gateway ist nicht auf Autostart gestellt '
            . '(System, MQTT Gateway). Es wird gesendet, aber vermutlich hoert niemand zu.');
    }
    $fehlnr = 0;
    $fehltext = '';
    $s = @stream_socket_client('udp://127.0.0.1:' . (int) $z['udpport'], $fehlnr, $fehltext, 2);
    if ($s === false) {
        gv_log_gebremst('mqtt_socket', 'MQTT: der UDP-Eingang des Gateways liess sich nicht '
            . 'oeffnen: ' . trim((string) $fehltext));
        return false;
    }
    /* Retain nach Hausstandard (M5, Entscheidung 3 vom 29.09.2026): Zustaende
     * gehen ueber den UDP-Eingang mit dem Befehl "retain" hinaus, alles mit
     * Zeitbezug und jede Dienstaussage mit "publish" (gv_mqtt_retain()).
     * Eine leere Nutzlast loescht ein zurueckbehaltenes Thema; sie geht
     * deshalb nur gewollt hinaus - fuer die Themen in $leeren (entfernte
     * Geraete, M7) - und sonst nie, auch nicht fuer einen Wert, der erst durch
     * das Saeubern leer wird. Nach je 20 Datagrammen 1 ms Pause (M6):
     * Stoesse ohne Pause gehen am Gateway-Eingang verloren (Regeln/07). */
    $n = 0;
    foreach ($leeren as $k) {
        @fwrite($s, 'retain ' . $praefix . '/' . $k . ' ');
        if (++$n % 20 === 0) {
            usleep(1000);
        }
    }
    foreach ($paare as $k => $v) {
        if ($v === null || $v === '') {
            continue;   // fehlender Wert: nichts senden statt eine erfundene 0
        }
        $wert = gv_mqtt_wert_saeubern($v);
        if ($wert === '') {
            continue;
        }
        $msg = (gv_mqtt_retain($k) ? 'retain ' : 'publish ') . $praefix . '/' . $k . ' ' . $wert;
        @fwrite($s, $msg);
        if (++$n % 20 === 0) {
            usleep(1000);
        }
    }
    fclose($s);
    return true;
}

/** Alle Themen, die der Dienst veroeffentlicht, mit ihrer Bedeutung. */
function gv_mqtt_themen()
{
    return array(
        'ok'                => 'GV_MQTT.OK',
        'geraete'           => 'GV_MQTT.GERAETE',
        'ts'                => 'GV_MQTT.TS',
        'lebt'              => 'GV_MQTT.LEBT',
        'fehler_folge'      => 'GV_MQTT.FEHLER_FOLGE',
        'geraetN/name'      => 'GV_MQTT.NAME',
        'geraetN/erreichbar' => 'GV_MQTT.ERREICHBAR',
        'geraetN/an'        => 'GV_MQTT.AN',
        'geraetN/hell'      => 'GV_MQTT.HELL',
        'geraetN/kelvin'    => 'GV_MQTT.KELVIN',
        'geraetN/r'         => 'GV_MQTT.R',
        'geraetN/g'         => 'GV_MQTT.G',
        'geraetN/b'         => 'GV_MQTT.B',
        'geraetN/hex'       => 'GV_MQTT.HEX',
        'geraetN/alter'     => 'GV_MQTT.ALTER',
        'geraetN/fehl'      => 'GV_MQTT.FEHL',
        /* Gruppe 3 / MQTT (0.9.30): Rundenzaehler des Dienstes; status/befehle sendet die Befehlsbruecke. */
        'status/zaehler'    => 'GV_MQTT.STATUS_ZAEHLER',
        'status/befehle'    => 'GV_MQTT.STATUS_BEFEHLE',
    );
}

/**
 * Geht ein Thema zurueckbehalten hinaus? (M5, Entscheidung 3 vom 29.09.2026)
 * Zustaende ja: name, an, hell, kelvin, r, g, b, hex, geraete. Nie: ok, ts,
 * lebt, fehler_folge (Dienstaussagen), alter, erreichbar, fehl (Zeitbezug).
 * EINE Stelle fuer Senden, Abraeumen und die Spalte im Reiter MQTT.
 */
function gv_mqtt_retain($thema)
{
    $basis = preg_replace('#^geraet(N|[0-9]+)/#', '', (string) $thema);
    return in_array($basis, array('geraete', 'name', 'an', 'hell', 'kelvin', 'r', 'g', 'b', 'hex'), true);
}

/**
 * Die MQTT-Paare einer Runde - EINE Stelle fuer den Dienst und die
 * Pruefzeile "Themenliste gegen Sendecode" im Reiter Test (M4).
 *
 *   erreichbar  aus dem Alter, dieselbe Rechnung wie gv_werte() (M2)
 *   Stoerung    bei erreichbar 0 gehen nur erreichbar, alter und fehl
 *               hinaus, nicht die Altwerte (M3)
 *
 * $neu ist die Geraeteliste des Abbilds, $kopf traegt ok, geraete,
 * fehler_folge und (seit 0.9.30) zaehler - den Rundenzaehler des Dienstes, der als status/zaehler hinausgeht
 * (Entwurf gv 2.2, E3). -1-Regel (E2): liefert eine frische Leuchte an, hell, kelvin, r, g oder b nicht, geht -1
 * hinaus (bis 0.9.29 gar nichts - Loxone behielt den Altwert); hex ist Text und bleibt dann aus.
 */
function gv_mqtt_paare($neu, $kopf, $cfg, $jetzt)
{
    $paare = array(
        'ok'           => (int) $kopf['ok'],
        'geraete'      => (int) $kopf['geraete'],
        'ts'           => (int) $jetzt,
        'lebt'         => 1,
        'fehler_folge' => (int) $kopf['fehler_folge'],
    );
    if (isset($kopf['zaehler']) && (int) $kopf['zaehler'] >= 0) {
        $paare['status/zaehler'] = (int) $kopf['zaehler'];
    }
    foreach ($neu as $nr => $e) {
        $pfx = 'geraet' . (int) $nr . '/';
        $ts_g = isset($e['ts']) ? (int) $e['ts'] : 0;
        $frisch = gv_geraet_frisch($e, $cfg, $jetzt);
        if ($frisch) {
            $paare[$pfx . 'name'] = isset($e['name']) ? $e['name'] : null;
        }
        $paare[$pfx . 'erreichbar'] = $frisch;
        $paare[$pfx . 'alter'] = $ts_g > 0 ? max(0, $jetzt - $ts_g) : -1;
        $paare[$pfx . 'fehl'] = isset($e['fehl']) ? (int) $e['fehl'] : 0;
        if (!$frisch) {
            continue;
        }
        foreach (array('an', 'hell', 'kelvin', 'r', 'g', 'b') as $f) {
            $paare[$pfx . $f] = isset($e[$f]) ? $e[$f] : -1;
        }
        if (isset($e['hex'])) {
            $paare[$pfx . 'hex'] = $e['hex'];
        }
    }
    return $paare;
}

/**
 * Aus der Deinstallation: die zurueckbehaltenen Themen DIESER Linie unter
 * dem eingestellten Praefix abraeumen (M5, Entscheidung 3). Betroffen ist
 * jede Nummer bis nr_hoechste, jede Nummer in der Konfiguration und im
 * letzten Abbild. Gesendet wird zweimal mit 1 s Abstand, weil der
 * UDP-Eingang des Gateways Datagramme verliert (Regeln/07); ob der Broker
 * sie vergessen hat, laesst sich von hier nicht nachlesen - das sagt die
 * Ausgabe. Liest nur (gv_config(false)), legt nichts an, schreibt kein
 * Protokoll. Rueckgabe: Zeilen fuer den Installer.
 */
function gv_mqtt_abraeumen()
{
    $cfg = gv_config(false);
    $praefix = trim((string) $cfg['mqtt_topic'], '/');
    if ($praefix === '' || !preg_match(gv_regeln()['topic'], $praefix)) {
        return array('<WARNING> MQTT: das Themenpraefix ist leer oder ungueltig - '
            . 'zurueckbehaltene Themen wurden nicht abgeraeumt.');
    }
    $z = gv_mqtt_zustand();
    if (!$z['udpport']) {
        return array('<INFO> MQTT: in general.json steht kein UDP-Eingangsport des Gateways - '
            . 'zurueckbehaltene Themen unter ' . $praefix . '/ wurden nicht abgeraeumt.');
    }
    $nummern = array();
    for ($i = 1; $i <= min(999, (int) $cfg['nr_hoechste']); $i++) {
        $nummern[$i] = true;
    }
    foreach ((array) $cfg['geraete'] as $g) {
        if (is_array($g) && isset($g['nr']) && (int) $g['nr'] > 0 && (int) $g['nr'] <= 999) {
            $nummern[(int) $g['nr']] = true;
        }
    }
    $l = gv_loxone();
    foreach ((isset($l['geraete']) && is_array($l['geraete'])) ? array_keys($l['geraete']) : array() as $nr) {
        if ((int) $nr > 0 && (int) $nr <= 999) {
            $nummern[(int) $nr] = true;
        }
    }
    ksort($nummern);
    $themen = array();
    foreach (array_keys(gv_mqtt_themen()) as $t) {
        if (strpos($t, 'geraetN/') === 0) {
            foreach (array_keys($nummern) as $nr) {
                $tt = 'geraet' . $nr . '/' . substr($t, 8);
                if (gv_mqtt_retain($tt)) {
                    $themen[] = $tt;
                }
            }
        } elseif (gv_mqtt_retain($t)) {
            $themen[] = $t;
        }
    }
    $fehlnr = 0;
    $fehltext = '';
    $s = @stream_socket_client('udp://127.0.0.1:' . (int) $z['udpport'], $fehlnr, $fehltext, 2);
    if ($s === false) {
        return array('<WARNING> MQTT: der UDP-Eingang des Gateways war nicht erreichbar - '
            . 'zurueckbehaltene Themen unter ' . $praefix . '/ wurden nicht abgeraeumt.');
    }
    $n = 0;
    for ($runde = 1; $runde <= 2; $runde++) {
        if ($runde > 1) {
            usleep(1000000);
        }
        foreach ($themen as $t) {
            @fwrite($s, 'retain ' . $praefix . '/' . $t . ' ');
            if (++$n % 20 === 0) {
                usleep(1000);
            }
        }
    }
    fclose($s);
    return array('<INFO> MQTT: ' . count($themen) . ' zurueckbehaltene Themen unter ' . $praefix
        . '/ mit leerer Nutzlast an den UDP-Eingang ' . (int) $z['udpport'] . ' des Gateways gesendet ('
        . $n . ' Datagramme in zwei Runden). Ob der Broker sie vergessen hat, wurde nicht nachgelesen: '
        . "mosquitto_sub -t '" . $praefix . "/#' --retained-only");
}

/**
 * Die letzten Zeilen des Mitschnitts, neueste zuerst.
 * Rueckgabe: array(Zeilen, Restlaufzeit in Sekunden, Dateigroesse).
 */
function gv_mitschnitt_lesen($anzahl = 200)
{
    $cfg = gv_config();
    $p = gv_paths();
    $datei = $p['logdir'] . '/mitschnitt.log';
    $bis = (int) (isset($cfg['mitschnitt_bis']) ? $cfg['mitschnitt_bis'] : 0);
    return array(
        is_file($datei) ? gv_log_ende($datei, $anzahl) : array(),
        max(0, $bis - time()),
        is_file($datei) ? (int) @filesize($datei) : 0,
    );
}

/* ==================================================================
 * Loxone-Vorlagen
 *
 * Nachbau der Bausteine aus LoxBerry::LoxoneTemplateBuilder; das Modul gibt es
 * nur in Perl. Attributreihenfolge, CRLF als Zeilenende und der Tabulator vor
 * den Kindelementen entsprechen dem geprueften PHP-Nachbau aus
 * LoxBerry-Plugin-APC-UPS (ap_xml_virtual_in_http).
 *
 * Alle drei Bauformen sind seit dem 20.08.2026 an eigenen Ausfuhren aus
 * Loxone Config gemessen, nicht an geerbten Mustern:
 *   VirtualOut       VQU_Govee UDP-Ausgang_Test.xml (Adresse /dev/udp/...)
 *   VirtualInHttp    VI_Rasenmaeher (LoxBerry-Plugin)_Test.xml
 * Die aelteren Muster VQ_GOVEE_*.xml vom 03.07.2026 sind dafuer nicht mehr
 * massgeblich - sie sind durch ein Werkzeug gelaufen, das sie normalisiert
 * hat, und tragen den kurzen Attributsatz.
 *
 * Der UTF-8-BOM ist gemessen gleichgueltig: dieselbe Datei mit und ohne BOM
 * wurde am 20.08.2026 beide eingelesen. Der Nachbau schreibt keinen.
 * ================================================================== */

function gv_x($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

/**
 * Virtueller Ausgang.
 *
 * Gemessen am 20.08.2026 an einer eigenen Ausfuhr aus Loxone Config
 * ("VO_Ausgang VQ1.xml", Adresse /dev/udp/192.0.2.10/4003). Bis dahin stand
 * hier die kurze Form, weil der lange Attributsatz nur an einem HTTP-Ausgang
 * belegt war und CmdOnMethod an einer Geraeteadresse wie eine Erfindung
 * ausgesehen haette.
 *
 * Die Messung sagt: Config schreibt an einem UDP-Ausgang denselben langen
 * Satz, CmdOnMethod="GET" eingeschlossen - obwohl dort nichts ueber HTTP
 * geht. Damit gilt EINE Bauform fuer beide Adressarten, und die getrennte
 * HTTP-Fassung ist entfallen.
 *
 * Ein ANALOGER Befehl traegt dabei vier Attribute mehr, zwischen RepeatRate
 * und HintText; der digitale hat sie nicht. Die Werte 10/10 sind die
 * gemessenen und bilden 1:1 ab.
 */
function gv_xml_virtual_out($kopf, $cmds)
{
    $crlf = "\r\n";
    $o = '<?xml version="1.0" encoding="utf-8"?>' . $crlf;
    $o .= '<VirtualOut ';
    $o .= 'HintText="" ';
    $o .= 'Title="' . gv_x($kopf['title']) . '" ';
    $o .= 'Comment="' . gv_x(isset($kopf['comment']) ? $kopf['comment'] : '') . '" ';
    $o .= 'Address="' . gv_x($kopf['address']) . '" ';
    $o .= 'CmdInit="" ';
    $o .= 'CloseAfterSend="true" ';
    $o .= 'CmdSep=""';
    $o .= '>' . $crlf;
    $o .= "\t" . '<Info templateType="3" minVersion="17010727"/>' . $crlf;
    foreach ($cmds as $c) {
        $analog = !empty($c['analog']);
        $o .= "\t" . '<VirtualOutCmd ';
        $o .= 'Title="' . gv_x($c['title']) . '" ';
        $o .= 'Comment="' . gv_x(isset($c['comment']) ? $c['comment'] : '') . '" ';
        $o .= 'CmdOnMethod="GET" ';
        $o .= 'CmdOffMethod="GET" ';
        $o .= 'CmdOn="' . gv_x($c['on']) . '" ';
        $o .= 'CmdOnHTTP="" ';
        $o .= 'CmdOnPost="" ';
        $o .= 'CmdOff="' . gv_x(isset($c['off']) ? $c['off'] : '') . '" ';
        $o .= 'CmdOffHTTP="" ';
        $o .= 'CmdOffPost="" ';
        $o .= 'CmdAnswer="" ';
        $o .= 'Analog="' . ($analog ? 'true' : 'false') . '" ';
        $o .= 'Repeat="0" ';
        $o .= 'RepeatRate="0" ';
        if ($analog) {
            $o .= 'SourceValLow="0" ';
            $o .= 'DestValLow="0" ';
            $o .= 'SourceValHigh="10" ';
            $o .= 'DestValHigh="10" ';
        }
        $o .= 'HintText=""';
        $o .= '/>' . $crlf;
    }
    $o .= '</VirtualOut>' . $crlf;
    return $o;
}

/**
 * Virtueller Eingang ueber HTTP.
 *
 * Gemessen an "VI_Rasenmaeher (LoxBerry-Plugin)_Test.xml" vom 12.08.2026 -
 * dieselbe Bauform, die diese Funktion erzeugt, unveraendert aus Loxone
 * Config. Bis 0.9.8 fehlten daraus: HintText am Wurzelelement, das
 * Info-Element, sowie Unit und HintText je Befehl.
 *
 * Zwei davon sind mehr als Kosmetik:
 *   Unit    ohne das Attribut steht am virtuellen Eingang eine nackte Zahl,
 *           und die Einheit findet nur, wer den Kommentar aufklappt.
 *   Signed  stand auf "false". ALTER und FEHL liefern seit 0.9.9 eine -1 fuer
 *           "nicht gemessen" - ohne Vorzeichen kaeme die nicht an.
 */
function gv_xml_virtual_in_http($kopf, $cmds)
{
    $crlf = "\r\n";
    $o = '<?xml version="1.0" encoding="utf-8"?>' . $crlf;
    $o .= '<VirtualInHttp ';
    $o .= 'HintText="" ';
    $o .= 'Title="' . gv_x($kopf['title']) . '" ';
    $o .= 'Comment="' . gv_x(isset($kopf['comment']) ? $kopf['comment'] : '') . '" ';
    $o .= 'Address="' . gv_x(isset($kopf['address']) ? $kopf['address'] : '') . '" ';
    $o .= 'PollingTime="' . gv_x(isset($kopf['polling']) ? $kopf['polling'] : '60') . '"';
    $o .= '>' . $crlf;
    $o .= "\t" . '<Info templateType="2" minVersion="17010727"/>' . $crlf;
    foreach ($cmds as $c) {
        $einheit = isset($c['einheit']) && $c['einheit'] !== ''
            ? '<v.0> ' . $c['einheit'] : '<v.0>';
        $o .= "\t" . '<VirtualInHttpCmd ';
        $o .= 'Title="' . gv_x($c['title']) . '" ';
        $o .= 'Comment="' . gv_x(isset($c['comment']) ? $c['comment'] : '') . '" ';
        $o .= 'Check="' . gv_x(isset($c['check']) ? $c['check'] : ' ') . '" ';
        $o .= 'Signed="true" ';
        $o .= 'Analog="true" ';
        $o .= 'SourceValLow="0" ';
        $o .= 'DestValLow="0" ';
        $o .= 'SourceValHigh="100" ';
        $o .= 'DestValHigh="100" ';
        $o .= 'DefVal="0" ';
        $o .= 'MinVal="' . gv_x(isset($c['min']) ? $c['min'] : '0') . '" ';
        $o .= 'MaxVal="' . gv_x(isset($c['max']) ? $c['max'] : '100') . '" ';
        $o .= 'Unit="' . gv_x($einheit) . '" ';
        $o .= 'HintText=""';
        $o .= '/>' . $crlf;
    }
    $o .= '</VirtualInHttp>' . $crlf;
    return $o;
}

/**
 * Die Werte des Status-Endpunkts: Einheit, Grenzen und Sprachschluessel.
 * MinVal/MaxVal werden realistisch gesetzt, nicht pauschal auf +/-2147483647:
 * Loxone zieht daraus die Reglergrenzen und die Plausibilitaetspruefung.
 */
/**
 * $g ist das Geraet, wenn es eines gibt. Dann werden die Kelvin-Grenzen aus
 * seiner Einstellung genommen statt pauschal 0 bis 10000: Loxone zieht daraus
 * die Reglergrenzen, und 0 K gibt es nicht.
 */
function gv_status_felder($g = null)
{
    /* $g bleibt Teil der Schnittstelle (Aufrufer reichen das Geraet weiter); die Kelvin-Grenzen haengen seit 0.9.30
     * nicht mehr an kmin/kmax (siehe unten). */
    /* Fuenftes Element: der KACHELNAME. Der Kommentar einer Vorlage wird in
     * Loxone Config zum Anzeigenamen und muss kurz sein; die Spalte
     * "Bedeutung" im Reiter Einbindung will dagegen den ganzen Satz. Zwei
     * Abnehmer, zwei Texte, EINE Liste - gemessen am 05.09.2026: zwoelf
     * Kommentare waren Saetze, der laengste 110 Zeichen. */
    return array(
        /* -1-Regel (Gruppe 3 / MQTT, 0.9.30, Entwurf gv E2): fehlt ein Wert, kommt -1 - MinVal -1 an den sechs
         * Feldern. KELVIN -1 bis 10000 statt kmin bis kmax: unter MinVal setzt Loxone den Standardwert 0, und 0
         * heisst hier "Farbe" (Regeln/07); kmax ist hoechstens 10000. */
        'AN'     => array('',  -1, 1,     'GV_FELD.AN',     'GV_KACHEL.AN'),
        'HELL'   => array('%', -1, 100,   'GV_FELD.HELL',   'GV_KACHEL.HELL'),
        'KELVIN' => array('K', -1, 10000, 'GV_FELD.KELVIN', 'GV_KACHEL.KELVIN'),
        'R'      => array('',  -1, 255,   'GV_FELD.R',      'GV_KACHEL.R'),
        'G'      => array('',  -1, 255,   'GV_FELD.G',      'GV_KACHEL.G'),
        'B'      => array('',  -1, 255,   'GV_FELD.B',      'GV_KACHEL.B'),
        'OK'     => array('',  0, 1,     'GV_FELD.OK',     'GV_KACHEL.OK'),
        /* -1 heisst "noch nie gemessen" - deshalb steht die Untergrenze auf
         * -1 und nicht auf 0. Neue Messgroessen werden hinten angehaengt,
         * damit bestehende Importe ihre Reihenfolge behalten. */
        /* MaxVal so, dass jeder erzeugbare Wert passt (U8): ueber MaxVal
         * macht Loxone aus dem Wert eine 0 (Regeln/07). Bis 0.9.22 standen
         * hier 86400 und 9999 - nach einem Tag Ausfall zeigte Loxone
         * ALTER=0 und FEHL=0, also "frisch". */
        'ALTER'  => array('s', -1, 2147483647, 'GV_FELD.ALTER', 'GV_KACHEL.ALTER'),
        'FEHL'   => array('', -1, 2147483647, 'GV_FELD.FEHL',  'GV_KACHEL.FEHL'),
        /* Seit 0.9.27 (Welle Bild 19 E3): das Lebenszeichen des Abrufdienstes, gv_zaehler(). Gehoert dem Dienst,
         * nicht der Leuchte - in der Sammelvorlage steht es deshalb einmal, nicht je Leuchte. */
        'ZAEHLER' => array('', -1, 999, 'GV_FELD.ZAEHLER', 'GV_KACHEL.ZAEHLER'),
    );
}

/** Text fuer ein XML-Attribut: Auszeichnung raus, Entitaeten aufloesen. */
function gv_klartext($schluessel)
{
    return trim(strip_tags(html_entity_decode(gv_t($schluessel), ENT_QUOTES, 'UTF-8')));
}

/**
 * Titel einer erzeugten Vorlage: fest deutsch (seit 0.9.27, Welle Bild 19 E6; Sprachregel 13.10.2026,
 * Regeln/07 "Sprache einer Loxone-Vorlage"). Gelesen wird derselbe Schluessel aus language_de.ini - die
 * Kommentare bleiben ueber gv_klartext() in der Sprache der Oberflaeche. Bis 0.9.26 kamen auch die Titel aus der
 * Oberflaechensprache; eine englische Oberflaeche legte "Lichtleiste - On/off" an, und Baustein-Liste, Bild und
 * Musterprojekt passten nicht mehr. Config benennt Importiertes nicht um: bestehende Projekte behalten ihre Namen.
 */
function gv_titel($schluessel)
{
    return trim(strip_tags(html_entity_decode(gv_t_de($schluessel), ENT_QUOTES, 'UTF-8')));
}

/** Wie gv_t(), aber immer aus language_de.ini (nur fuer gv_titel()); fehlt der Schluessel dort, gilt gv_t(). */
function gv_t_de($schluessel)
{
    static $texte = null;
    if ($texte === null) {
        /* Dieselbe Pfadregel wie gv_t(). */
        $home = gv_paths()['home'];
        $ordner = basename(dirname(__FILE__));
        $pfad = $home !== '' ? $home . '/templates/plugins/' . $ordner . '/lang' : '';
        if ($pfad === '' || !is_dir($pfad)) {
            $pfad = dirname(dirname(dirname(__FILE__))) . '/templates/lang';
        }
        $texte = @parse_ini_file($pfad . '/language_de.ini', true, INI_SCANNER_RAW);
        if (!is_array($texte)) {
            $texte = array();
        }
        foreach ($texte as $ab => $paare) {
            if (!is_array($paare)) {
                continue;
            }
            foreach ($paare as $s => $w) {
                $texte[$ab][$s] = trim((string) $w, '"');
            }
        }
    }
    $teile = array_pad(explode('.', $schluessel, 2), 2, '');
    return isset($texte[$teile[0]][$teile[1]]) ? $texte[$teile[0]][$teile[1]] : gv_t($schluessel);
}

/**
 * Virtueller Ausgang je Geraet: Loxone spricht dabei UNMITTELBAR mit der
 * Leuchte, ohne Umweg ueber den LoxBerry. Das ist der schnellste Weg fuer
 * Ein/Aus, Helligkeit und Farbe - der LoxBerry wird dafuer nicht gebraucht.
 *
 * Rueckgabe: array(Name, Inhalt)
 */
function gv_vorlage_ausgang($nummer = 1)
{
    $g = gv_geraet($nummer);
    if ($g === null || $g['art'] !== 'lan') {
        return array('', '');
    }
    $name = $g['name'];
    $cmds = array();
    $cmds[] = array(
        'title'   => $name . ' - ' . gv_titel('GV_XML.EINAUS'),
        'on'      => gv_cmd_schalten(1),
        'off'     => gv_cmd_schalten(0),
        'analog'  => false,
    );
    $cmds[] = array(
        'title'   => $name . ' - ' . gv_titel('GV_XML.HELL'),
        'comment' => gv_klartext('GV_XML.HELL_K'),
        'on'      => str_replace('"value":100', '"value":<v.0>', gv_cmd_helligkeit(100)),
        'analog'  => true,
    );
    $cmds[] = array(
        'title'   => $name . ' - ' . gv_titel('GV_XML.KELVIN'),
        'comment' => sprintf(gv_klartext('GV_XML.KELVIN_K'), $g['kmin'], $g['kmax']),
        'on'      => str_replace('"colorTemInKelvin":4000', '"colorTemInKelvin":<v.0>', gv_cmd_kelvin(4000)),
        'analog'  => true,
    );
    foreach (array(
        array('GV_XML.WARMWEISS', $g['kmin']),
        array('GV_XML.NEUTRALWEISS', 4000),
        array('GV_XML.KALTWEISS', $g['kmax']),
    ) as $w) {
        $cmds[] = array(
            'title'  => $name . ' - ' . gv_titel($w[0]) . ' ' . $w[1] . ' K',
            'on'     => gv_cmd_kelvin($w[1]),
            'analog' => false,
        );
    }
    foreach (array(
        array('GV_XML.ROT',   255, 0, 0),
        array('GV_XML.GRUEN', 0, 255, 0),
        array('GV_XML.BLAU',  0, 0, 255),
    ) as $w) {
        $cmds[] = array(
            'title'  => $name . ' - ' . gv_titel($w[0]),
            'on'     => gv_cmd_farbe($w[1], $w[2], $w[3]),
            'analog' => false,
        );
    }
    $cmds[] = array(
        'title'   => $name . ' - ' . gv_titel('GV_XML.STATUS'),
        'comment' => gv_klartext('GV_XML.STATUS_K'),
        'on'      => gv_msg('devStatus', new stdClass()),
        'analog'  => false,
    );

    return array(
        'VQ_GOVEE_' . preg_replace('/[^A-Za-z0-9_]/', '_', $name) . '.xml',
        gv_xml_virtual_out(array(
            'title'   => 'GOVEE ' . $name . ($g['sku'] !== '' ? ' (' . $g['sku'] . ')' : ''),
            'comment' => sprintf(gv_klartext('GV_XML.KOPF_AUSGANG'), $g['ip']),
            'address' => '/dev/udp/' . $g['ip'] . '/' . GV_PORT_BEFEHL,
        ), $cmds),
    );
}

/**
 * Virtueller Ausgang mit den Szenen und dem Prozentbalken. Getrennt vom
 * Grundbefehlssatz, weil die ptReal-Befehle geraeteabhaengig sind: eine Szene
 * der einen Leuchte kann bei einer anderen nichts bewirken.
 */
function gv_vorlage_szenen($nummer = 1)
{
    $g = gv_geraet($nummer);
    if ($g === null || $g['art'] !== 'lan') {
        return array('', '');
    }
    $cmds = array();
    foreach (gv_szenen_alle() as $schluessel => $szene) {
        $cmds[] = array(
            'title'   => $g['name'] . ' - '
                       . (!empty($szene['eigen'])
                          ? trim(strip_tags(html_entity_decode($szene['name'], ENT_QUOTES, 'UTF-8')))
                          : gv_titel($szene['name']))
                       . ' (' . $szene['sku'] . ')',
            'comment' => sprintf(gv_klartext('GV_XML.SZENE_K'), $szene['sku'], count($szene['cmd'])),
            'on'      => gv_pt_nachricht($szene['cmd']),
            'analog'  => false,
        );
    }
    if ($g['pixel'] > 0) {
        for ($p = 0; $p <= 100; $p += 10) {
            $bef = gv_pt_balken($p, array(0x64, 0x64, 0x00), $g['pixel']);
            if ($bef === null) {
                continue;
            }
            $cmds[] = array(
                'title'   => $g['name'] . ' - ' . sprintf(gv_titel('GV_XML.BALKEN'), $p),
                'comment' => sprintf(gv_klartext('GV_XML.BALKEN_K'), $g['pixel']),
                'on'      => gv_pt_nachricht($bef),
                'analog'  => false,
            );
        }
    }
    /* Segmentbefehle. Bis 0.9.8 waren Segmente nur ueber die Oberflaeche und
     * den Endpunkt erreichbar, obwohl der Hinweistext im Reiter sie neben
     * Szenen und Balken nennt. Feste Muster, weil ein virtueller Ausgang
     * keine Zeichenkette traegt: die freie Form bleibt dem Endpunkt. */
    if ($g['pixel'] > 0) {
        $muster = array(
            array('GV_XML.SEG_ALLE_ROT',   array(array('ids' => range(0, $g['pixel'] - 1), 'rgb' => array(255, 0, 0)))),
            array('GV_XML.SEG_ALLE_GRUEN', array(array('ids' => range(0, $g['pixel'] - 1), 'rgb' => array(0, 255, 0)))),
            array('GV_XML.SEG_ALLE_AUS',   array()),
        );
        if ($g['pixel'] >= 2) {
            $halb = (int) floor($g['pixel'] / 2);
            $muster[] = array('GV_XML.SEG_HAELFTEN', array(
                array('ids' => range(0, $halb - 1), 'rgb' => array(255, 0, 0)),
                array('ids' => range($halb, $g['pixel'] - 1), 'rgb' => array(0, 0, 255)),
            ));
        }
        foreach ($muster as $m) {
            $bef = gv_pt_graffiti(0x09, 0x00, 0x00, array(0, 0, 0), $m[1]);
            if ($bef === null) {
                continue;
            }
            $cmds[] = array(
                'title'   => $g['name'] . ' - ' . gv_titel($m[0]),
                'comment' => sprintf(gv_klartext('GV_XML.SEG_K'), $g['pixel']),
                'on'      => gv_pt_nachricht($bef),
                'analog'  => false,
            );
        }
    }

    return array(
        'VQ_GOVEE_' . preg_replace('/[^A-Za-z0-9_]/', '_', $g['name']) . '_Szenen.xml',
        gv_xml_virtual_out(array(
            'title'   => 'GOVEE ' . $g['name'] . ' ' . gv_titel('GV_XML.SZENEN'),
            'comment' => sprintf(gv_klartext('GV_XML.KOPF_SZENEN'), $g['ip']),
            'address' => '/dev/udp/' . $g['ip'] . '/' . GV_PORT_BEFEHL,
        ), $cmds),
    );
}

/**
 * Virtueller Ausgang ueber den LoxBerry.
 *
 * Der Unterschied zu gv_vorlage_ausgang() ist nicht der Umweg, sondern der
 * Wertplatzhalter: ein <v.0> traegt EINEN Analogwert, und der Endpunkt kann
 * daraus etwas machen, was die Leuchte unmittelbar nicht annimmt.
 *
 *   Balken     stufenlos statt in elf festen Stufen - die Szenenvorlage
 *              braucht dafuer bisher elf einzelne Befehle
 *   Farbe      als eine Zahl r*65536 + g*256 + b; drei Farbkanaele passen
 *              durch einen einzigen Platzhalter sonst nicht durch
 *   Szene      nach Kennung 0..255, ohne Katalogeintrag
 *   Helligkeit 0 schaltet hier wirklich aus
 *
 * Der Preis: es geht nur, solange der LoxBerry laeuft und der Dienst steht.
 * Deshalb ERSETZT diese Vorlage die beiden anderen nicht, sie kommt dazu.
 */
function gv_vorlage_lox($nummer = 1)
{
    $g = gv_geraet($nummer);
    if ($g === null) {
        return array('', '');
    }
    $p = gv_paths();
    $host = gv_host();
    $pfad = '/plugins/' . $p['plugin'] . '/index.php?token=' . gv_token()
          . '&aktion=%s&geraet=' . (int) $nummer;
    $name = $g['name'];
    /* Der Zusatz macht die Titel dieser Datei von denen des unmittelbaren
     * Ausgangs unterscheidbar. Beide Dateien darf ein Anwender einlesen -
     * sie sind zwei Wege zur selben Leuchte -, und in der Bausteinsuche von
     * Loxone Config fehlt der Geraeteknoten: zwei gleich benannte Bausteine
     * sind dort nicht auseinanderzuhalten. Gemessen am 05.09.2026: 128
     * Bausteine, 104 verschiedene Titel. Der SUCHTEXT bleibt unberuehrt. */
    $lb_zusatz = ' ' . gv_titel('GV_XML.LOX_UEBER');
    $cmds = array();

    $cmds[] = array(
        'title'  => $name . ' - ' . gv_titel('GV_XML.EINAUS') . $lb_zusatz,
        'on'     => sprintf($pfad, 'ein'),
        'off'    => sprintf($pfad, 'aus'),
        'analog' => false,
    );
    $cmds[] = array(
        'title'   => $name . ' - ' . gv_titel('GV_XML.HELL') . $lb_zusatz,
        'comment' => gv_klartext('GV_XML.LOX_HELL_K'),
        'on'      => sprintf($pfad, 'hell') . '&wert=<v.0>',
        'analog'  => true,
    );
    $cmds[] = array(
        'title'   => $name . ' - ' . gv_titel('GV_XML.KELVIN') . $lb_zusatz,
        'comment' => sprintf(gv_klartext('GV_XML.KELVIN_K'), $g['kmin'], $g['kmax']),
        'on'      => sprintf($pfad, 'kelvin') . '&wert=<v.0>',
        'analog'  => true,
    );
    $cmds[] = array(
        'title'   => $name . ' - ' . gv_titel('GV_XML.LOX_FARBE') . $lb_zusatz,
        'comment' => gv_klartext('GV_XML.LOX_FARBE_K'),
        'on'      => sprintf($pfad, 'farbe') . '&wert=<v.0>',
        'analog'  => true,
    );
    /* 0.9.40: die Zahl eines Farbkreises der Lichtsteuerung (RGB in Prozent oder Lumitech), mit <v> wie gemessen.
     * Wirkt nur mit dem Haken "Farbe aus einer Lichtsteuerung annehmen"; ueber LAN und Cloud, weil sie in hell + farbe
     * bzw. hell + kelvin zerfaellt. */
    $cmds[] = array(
        /* Titel nach der Form dieser Datei ("<Leuchte> - <Befehl> (ueber LoxBerry)"), nicht "Govee ..." wie in der
         * MQTT-Vorlage: Config zeigt Bausteine ohne Geraeteknoten, der Leuchtenname gehoert hinein (siehe oben). */
        'title'   => $name . ' - ' . gv_titel('GV_XML.LOX_LOXFARBE') . $lb_zusatz,
        'comment' => gv_klartext('GV_XML.LOX_LOXFARBE_K'),
        'on'      => sprintf($pfad, 'loxfarbe') . '&wert=' . gv_loxfarbe_platzhalter('loxfarbe', '<v.0>'),
        'analog'  => true,
    );
    /* Ueber die Cloud gibt es keine Szenen - gv_befehl_cloud() lehnt sie ab.
     * Ein Baustein, der nie wirkt, gehoert nicht in die Vorlage (U9). */
    if ($g['art'] !== 'cloud') {
        $cmds[] = array(
            'title'   => $name . ' - ' . gv_titel('GV_XML.LOX_SZENENR') . $lb_zusatz,
            'comment' => gv_klartext('GV_XML.LOX_SZENENR_K'),
            'on'      => sprintf($pfad, 'szene') . '&nr=<v.0>',
            'analog'  => true,
        );
    }
    /* Segmente (Balken) gibt es ebenfalls nur ueber LAN (Pruefung 29.09.2026). */
    if ($g['pixel'] > 0 && $g['art'] !== 'cloud') {
        $cmds[] = array(
            'title'   => $name . ' - ' . gv_titel('GV_XML.LOX_BALKEN') . $lb_zusatz,
            'comment' => sprintf(gv_klartext('GV_XML.LOX_BALKEN_K'), $g['pixel']),
            'on'      => sprintf($pfad, 'balken') . '&wert=<v.0>',
            'analog'  => true,
        );
    }
    $cmds[] = array(
        'title'   => $name . ' - ' . gv_titel('GV_XML.LOX_ABRUF') . $lb_zusatz,
        'comment' => gv_klartext('GV_XML.LOX_ABRUF_K'),
        'on'      => sprintf($pfad, 'abruf'),
        'analog'  => false,
    );

    return array(
        'VQ_GOVEE_' . preg_replace('/[^A-Za-z0-9_]/', '_', $name) . '_ueber_LoxBerry.xml',
        gv_xml_virtual_out(array(
            'title'   => 'GOVEE ' . $name . ' ' . gv_titel('GV_XML.LOX_UEBER'),
            'comment' => gv_klartext('GV_XML.KOPF_LOX'),
            'address' => 'http://' . $host,
        ), $cmds),
    );
}

/**
 * Virtueller Eingang: Loxone holt den Zustand vom Plugin ab. Das geht nur
 * ueber den LoxBerry, weil ein virtueller Eingang die UDP-Antwort auf Port
 * 4002 nur dann sieht, wenn der LoxBerry sie nicht schon abgeholt hat.
 */
function gv_vorlage_eingang($nummer = 1)
{
    $g = gv_geraet($nummer);
    if ($g === null) {
        return array('', '');
    }
    $p = gv_paths();
    $host = gv_host();
    $cmds = array();
    foreach (gv_status_felder($g) as $feld => $info) {
        $cmds[] = array(
            'title'   => 'GOVEE_' . (int) $nummer . '_' . $feld,
            /* Die Einheit steht im ATTRIBUT, nicht im Kommentar.
             *
             * Gemessen am 20.08.2026 an einer Projektdatei, in die diese
             * Vorlage eingelesen wurde: Loxone Config legt sie als
             * KINDELEMENT ab, nicht als Attribut des Befehls -
             *   <Display Type="2" Unit="&lt;v.0&gt; K" StateOnly="true"/>
             * Wer im Projekt nach einem Unit an <C Type="VirtualHttpInCmd">
             * sucht, findet keines und schliesst daraus das Falsche. Genau
             * das ist mir passiert; der Kommentar stand danach kurzzeitig
             * doppelt mit der Einheit da. */
            'comment' => gv_klartext($info[4]),
            'einheit' => $info[0],
            /* Das Trennzeichen gehoert in den Suchtext. Loxone sucht woertlich
             * und nimmt den ERSTEN Treffer; ohne das Semikolon findet "R="
             * auch das R in "ALTER=". Heute geht das gut, weil R vor ALTER
             * steht - das ist eine Wette auf die Reihenfolge der Zeile und
             * keine Eigenschaft. */
            'check'   => '\i;' . $feld . '=\i\v',
            'min'     => $info[1],
            'max'     => $info[2],
        );
    }
    $adresse = 'http://' . $host . '/plugins/' . $p['plugin']
             . '/index.php?token=' . gv_token() . '&aktion=status&geraet=' . (int) $nummer;
    return array(
        'VI_GOVEE_' . preg_replace('/[^A-Za-z0-9_]/', '_', $g['name']) . '.xml',
        gv_xml_virtual_in_http(array(
            'title'   => 'GOVEE ' . $g['name'] . ' ' . gv_titel('GV_XML.ZUSTAND'),
            'address' => $adresse,
            'polling' => '60',
            // Seit 0.9.28 ohne Erzeugungsdatum, wie Musterprojekt/vorlagen_w19/VI_govee.xml (Pflegewelle 21).
            'comment' => gv_klartext('GV_XML.KOPF_EINGANG'),
        ), $cmds),
    );
}

/**
 * Ein virtueller Eingang fuer ALLE Leuchten.
 *
 * Bis 0.9.8 holte Loxone je Geraet einen eigenen Eingang; bei acht Leuchten
 * sind das acht Abrufe je Takt, die alle dieselbe Datei lesen. Diese Vorlage
 * fragt einmal und verteilt die Werte.
 *
 * Sie ist eine ALTERNATIVE zu den Einzeldateien, kein Zusatz: beide eingelesen
 * sind zwei Bausteine auf derselben Leuchte (die Titel unterscheiden sich durch
 * GOVEE_ALLE_). Das steht auch im Kommentar der Datei, wo es beim Import
 * mitwandert. ZAEHLER gehoert dem Dienst und steht einmal im Kopf der Zeile
 * (GOVEE_ALLE_ZAEHLER, seit 0.9.27).
 */
function gv_vorlage_eingang_alle()
{
    $geraete = gv_geraete();
    if (!$geraete) {
        return array('', '');
    }
    $p = gv_paths();
    $host = gv_host();
    $cmds = array();
    foreach ($geraete as $nr => $g) {
        foreach (gv_status_felder($g) as $feld => $info) {
            if ($feld === 'ZAEHLER') {
                continue;   // gehoert dem Dienst, steht einmal im Kopf (siehe unten)
            }
            $cmds[] = array(
                /* Eigenes Praefix: die Einzeldateien tragen GOVEE_<nr>_<FELD>,
                 * und das ist die bestehende Linie - sie behaelt ihre Namen.
                 * Diese Datei ist eine Alternative dazu, aber wer beide
                 * einliest, haette sonst zweimal denselben Titel. */
                'title'   => 'GOVEE_ALLE_' . (int) $nr . '_' . $feld,
                'comment' => $g['name'] . ': ' . gv_klartext($info[4]),
                'einheit' => $info[0],
                'check'   => '\i;G' . (int) $nr . '_' . $feld . '=\i\v',
                'min'     => $info[1],
                'max'     => $info[2],
            );
        }
    }
    /* Seit 0.9.27 (Welle Bild 19 E3): das Lebenszeichen des Abrufdienstes, einmal fuer alle Leuchten - die
     * Sammelzeile traegt es im Kopf (GOVEE;OK=..;N=..;ALTER=..;ZAEHLER=..), die Geraetezeilen nicht. Der Suchtext
     * ohne G<n>_ trifft nur dort. */
    $zinfo = gv_status_felder();
    $cmds[] = array(
        'title'   => 'GOVEE_ALLE_ZAEHLER',
        'comment' => gv_klartext($zinfo['ZAEHLER'][4]),
        'einheit' => $zinfo['ZAEHLER'][0],
        'check'   => '\i;ZAEHLER=\i\v',
        'min'     => $zinfo['ZAEHLER'][1],
        'max'     => $zinfo['ZAEHLER'][2],
    );
    $adresse = 'http://' . $host . '/plugins/' . $p['plugin']
             . '/index.php?token=' . gv_token() . '&aktion=status&geraet=alle';
    return array(
        'VI_GOVEE_alle.xml',
        gv_xml_virtual_in_http(array(
            'title'   => 'GOVEE ' . gv_titel('GV_XML.ZUSTAND_ALLE'),
            'address' => $adresse,
            'polling' => '60',
            // Seit 0.9.29 ohne Erzeugungsdatum, wie die Zustandsvorlage je Geraet (Pflegewelle 22).
            'comment' => sprintf(gv_klartext('GV_XML.KOPF_ALLE'), count($geraete)),
        ), $cmds),
    );
}

/* ==================================================================
 * MQTT-Namen, Abo-Datei und Befehlsbruecke (Gruppe 3 / MQTT, 0.9.30)
 *
 * Grundlage: Musterprojekt/entwurf_gruppe3_gv.txt (E1-E20), ENTSCHEIDUNGEN_GRUPPE3_MQTT.md, Bauvorschrift
 * wz_bild/GRUPPE3_BAUVORSCHRIFT.md. Werte gehen ueber das MQTT-Gateway an Virtuelle Eingaenge (KEINE Importvorlage
 * fuer Werte, Nachtrag 2 Gruppe 1); Befehle aus Loxone nimmt die gemeinsame Befehlsbruecke an
 * (bin/befehlsbruecke.php byte-gleich die Stammfassung Werkzeuge/gemeinsam/, linieneigen nur bin/befehle_zuordnung.php).
 * ================================================================== */

/**
 * Der Ordner der Warteschlange (E1, Pflicht vor dem Anschluss der Bruecke). Bis 0.9.29 lag sie unter
 * data/plugins/<ordner>/befehle/ - genau dort fuehrt die Befehlsbruecke fest ihren Zustand (befehle/zustand.json,
 * waechter.json, mosquitto/). Der Dienst liest seine Warteschlange alle 0,2 s und loescht jede *.json darin; er haette
 * die Dateien der Bruecke gefressen. EINE Stelle fuer gv_befehl_absetzen(), den Dienst und die Selbstpruefung.
 */
function gv_warteschlange_ordner()
{
    return gv_paths()['datadir'] . '/warteschlange';
}

/**
 * Die Einstellungsschluessel, die erst nach einer Fassung dazukamen (befehle_mqtt_ein seit 0.9.30, loxfarbe_ein seit
 * 0.9.40): fehlen sie in einer Sicherung, behalten sie seit 0.9.42 ihren geltenden Wert, und die Meldung nennt sie
 * ('fehlt' => 'behalten' in gv_sicherung_beschreibung(); Regel 6 des Sicherungsmoduls, Entscheidung des Hausherrn
 * 12.11.2026 "Ja, behalten"). Bis 0.9.41 galt ihre Vorgabe (ab Werk aus).
 */
function gv_spaet_schluessel()
{
    return array('befehle_mqtt_ein', 'loxfarbe_ein');
}

/**
 * Der Name, unter dem das MQTT-Gateway ein Thema an den Miniserver gibt: Praefix/Thema, "/", "%" und Leerzeichen
 * werden "_" (Regeln/07, Umbenennungsregel beider Gateway-Fassungen; Midea2Lox 4.5.17 am Geraet gemessen).
 */
function gv_mqtt_gateway_name($thema, $praefix = null)
{
    if ($praefix === null) {
        $c = gv_config(false);
        $praefix = trim((string) $c['mqtt_topic'], '/');
    }
    return str_replace(array('/', '%', ' '), '_', $praefix . '/' . (string) $thema);
}

/** Datenpunkte, die unter Gateway V2 "Noncached" brauchen (E6): status/befehle geht jede Minute mit gleichem Wert vom
 *  Waechter der Bruecke - mit der Doppelt-Sperre des Gateway-Zwischenspeichers fehlte es nach einem Neustart des
 *  Miniservers (wie Robonect E9). */
function gv_mqtt_noncached()
{
    return array('status/befehle');
}

/**
 * Die Namenstabelle (Reiter "Einbindung in Loxone", Schritt 3) - EINE Liste fuer Tabelle, Hakenliste und
 * Selbstpruefung (Entwurf gv 2.4). Reihenfolge wie im Entwurf: die Themen des Musterprojekts (Leuchte, dann Dienst),
 * danach die uebrigen. Die Themen des Dienstes (status/..., ok, ts ...) stehen nur bei der ersten Leuchte:
 * $mit_dienst null heisst "bei Leuchte 1"; die Oberflaeche gibt fuer die erste EINGERICHTETE Leuchte true (sie kann
 * eine andere Nummer tragen). Rueckgabe je Zeile array('thema',
 * 'name', 'bedeutung', 'art' zahl|text, 'bereich', 'noncached' bool, 'im_muster' bool).
 */
function gv_mqtt_namen($nr = 1, $mit_dienst = null)
{
    $nr = max(1, (int) $nr);
    if ($mit_dienst === null) {
        $mit_dienst = ($nr === 1);
    }
    $felder = gv_status_felder();
    $f = function ($feld) use ($felder) {
        $i = $felder[$feld];
        return $i[1] . "\u{2026}" . $i[2] . ($i[0] !== '' ? ' ' . $i[0] : '');
    };
    /* thema (geraetN = diese Leuchte), Bedeutung, Bereich, Text?, im Musterprojekt? (E5) */
    $zeilen = array(
        array('geraetN/erreichbar', 'GV_MQTT.ERREICHBAR', '0/1', false, true),
        array('geraetN/alter', 'GV_MQTT.ALTER', $f('ALTER'), false, true),
        array('geraetN/fehl', 'GV_MQTT.FEHL', $f('FEHL'), false, true),
        array('geraetN/an', 'GV_MQTT.AN', $f('AN'), false, true),
        array('geraetN/hell', 'GV_MQTT.HELL', $f('HELL'), false, true),
        array('geraetN/kelvin', 'GV_MQTT.KELVIN', $f('KELVIN'), false, true),
        array('geraetN/r', 'GV_MQTT.R', $f('R'), false, true),
        array('geraetN/g', 'GV_MQTT.G', $f('G'), false, true),
        array('geraetN/b', 'GV_MQTT.B', $f('B'), false, true),
        array('status/zaehler', 'GV_MQTT.STATUS_ZAEHLER', "0\u{2026}999", false, true),
        array('status/befehle', 'GV_MQTT.STATUS_BEFEHLE', "-1\u{2026}1", false, true),
        array('ok', 'GV_MQTT.OK', '0/1', false, false),
        array('geraete', 'GV_MQTT.GERAETE', "0\u{2026}99", false, false),
        array('ts', 'GV_MQTT.TS', 'Unix s', false, false),
        array('lebt', 'GV_MQTT.LEBT', '1', false, false),
        array('fehler_folge', 'GV_MQTT.FEHLER_FOLGE', "0\u{2026}", false, false),
        array('geraetN/name', 'GV_MQTT.NAME', '', true, false),
        array('geraetN/hex', 'GV_MQTT.HEX', 'RRGGBB', true, false),
    );
    $nc = gv_mqtt_noncached();
    $aus = array();
    foreach ($zeilen as $z) {
        $je = strpos($z[0], 'geraetN/') === 0;
        if (!$mit_dienst && !$je) {
            continue;
        }
        $t = $je ? 'geraet' . $nr . '/' . substr($z[0], 8) : $z[0];
        $aus[] = array('thema' => $t, 'name' => gv_mqtt_gateway_name($t), 'bedeutung' => gv_t($z[1]),
                       'art' => $z[3] ? 'text' : 'zahl', 'bereich' => $z[2],
                       'noncached' => in_array($z[0], $nc, true), 'im_muster' => $z[4]);
    }
    return $aus;
}

/** Hakenliste fuer Gateway V2 (E6): die Zeilen der Namenstabelle mit im_muster - Leuchte 1: 11 (alle Zahl), davon
 *  1 Noncached; je weitere Leuchte 9. Rueckgabe je Zeile array(thema voll, Name in Loxone, Bedeutung, art, noncached). */
function gv_mqtt_hakenliste($nr = 1, $mit_dienst = null)
{
    $c = gv_config(false);
    $p = trim((string) $c['mqtt_topic'], '/');
    $aus = array();
    foreach (gv_mqtt_namen($nr, $mit_dienst) as $z) {
        if ($z['im_muster']) {
            $aus[] = array($p . '/' . $z['thema'], $z['name'], $z['bedeutung'], $z['art'], $z['noncached']);
        }
    }
    return $aus;
}

/** Die Haken fuer Gateway V2 aller eingerichteten Leuchten; die Themen des Dienstes nur bei der ersten. */
function gv_v2_haken_soll()
{
    $soll = array();
    foreach (array_keys(gv_geraete(gv_config(false))) ?: array(1) as $i => $nr) {
        foreach (gv_mqtt_hakenliste($nr, $i === 0) as $z) {
            $soll[] = array('thema' => $z[0], 'name' => $z[1], 'noncached' => (bool) $z[4]);
        }
    }
    return $soll;
}

/**
 * Stehen unter Gateway V2 die Haken (config/system/subscriptions.json)? Rueckgabe array(1|0|2, Text): 1 alle Datenpunkte
 * der Hakenliste angehakt und die Noncached-Themen so markiert; 0 es fehlt etwas; 2 nicht feststellbar oder Gateway V1.
 */
function gv_mqtt_v2_haken_lage()
{
    $m = gv_mqtt_zustand();
    $p = gv_paths();
    if ((int) $m['fassung'] === 0 || $p['home'] === '') {
        return array(2, gv_t('TEST.A_V2_UNKLAR'));
    }
    if ((int) $m['fassung'] < 2) {
        return array(2, gv_t('TEST.A_V2_V1'));
    }
    $abo = gesund_abos(gesund_json($p['home'] . '/config/system/subscriptions.json'));
    if ($abo === null) {
        return array(2, gv_t('TEST.A_V2_UNKLAR'));
    }
    $soll = gv_v2_haken_soll();
    $fehlt = array();
    $ohne = array();
    $n_nc = 0;
    foreach ($soll as $z) {
        if ($z['noncached']) {
            $n_nc++;
        }
        if (!array_key_exists($z['thema'], $abo)) {
            $fehlt[] = $z['thema'];
        } elseif ($z['noncached'] && !$abo[$z['thema']]) {
            $ohne[] = $z['thema'];
        }
    }
    if (!$fehlt && !$ohne) {
        return array(1, sprintf(gv_t('TEST.A_V2_OK'), count($soll), $n_nc));
    }
    return array(0, sprintf(gv_t('TEST.A_V2_FEHLT'), $fehlt ? gv_e(implode(', ', $fehlt)) : '-',
        $ohne ? gv_e(implode(', ', $ohne)) : '-'));
}

/**
 * Selbstpruefung "Namenstabelle gegen den Sendecode" (Eichung wie Abfuhrkalender B58): jeder Name der Tabelle ist ein
 * Name, unter dem das Gateway sendet, und jedes gesendete Thema steht in der Tabelle. Gesendet = gv_mqtt_paare() fuer
 * eine Leuchte, die jeden Wert liefert, dazu status/befehle (bb_status_senden() der Bruecke).
 * Rueckgabe array(1|0, Text).
 */
function gv_mqtt_namen_probe()
{
    $jetzt = time();
    $probe = array(1 => array('name' => 'Probe', 'art' => 'lan', 'ts' => $jetzt, 'ok' => 1, 'fehl' => 0, 'an' => 1,
        'hell' => 50, 'kelvin' => 3000, 'r' => 1, 'g' => 2, 'b' => 3, 'hex' => '010203'));
    $gesendet = array_keys(gv_mqtt_paare($probe, array('ok' => 1, 'geraete' => 1, 'fehler_folge' => 0, 'zaehler' => 0),
        gv_vorgaben(), $jetzt));
    $gesendet[] = 'status/befehle';
    $soll = array();
    foreach ($gesendet as $t) {
        $soll[] = gv_mqtt_gateway_name($t);
    }
    $ist = array();
    foreach (gv_mqtt_namen(1) as $z) {
        $ist[] = $z['name'];
    }
    $nur_tabelle = array_values(array_diff($ist, $soll));
    $nur_gesendet = array_values(array_diff($soll, $ist));
    if ($nur_tabelle || $nur_gesendet) {
        return array(0, sprintf(gv_t('TEST.A_NAMEN_FEHL'), $nur_tabelle ? gv_e(implode(', ', $nur_tabelle)) : '-',
            $nur_gesendet ? gv_e(implode(', ', $nur_gesendet)) : '-'));
    }
    return array(1, sprintf(gv_t('TEST.A_NAMEN_OK'), count($ist)));
}

/**
 * Die Abo-Datei fuer Gateway V1 (E16, Bauart Robonect mo_abo_datei(), Ferien fer_abo_datei()):
 * config/plugins/<ordner>/mqtt_subscriptions.cfg mit "<praefix>/#". Das Archiv bringt sie mit "govee/#"; beim
 * Speichern des Reiters MQTT und in postinstall.sh wird sie auf das eingestellte Praefix nachgefuehrt. Ob Gateway V2
 * die Datei liest, ist nicht gemessen. Geschrieben wird nur in einer Anlage, nie vom unangemeldeten Endpunkt.
 * Rueckgabe array(pfad, steht das Abo darin?).
 */
function gv_abo_datei($schreiben = false)
{
    $p = gv_paths();
    $c = gv_config(false);
    $pfad = $p['configdir'] . '/mqtt_subscriptions.cfg';
    $soll = trim((string) $c['mqtt_topic'], '/') . '/#';
    $roh = is_readable($pfad) ? (string) @file_get_contents($pfad) : '';
    $da = in_array($soll, array_map('trim', preg_split('/\r?\n/', $roh)), true);
    if ($schreiben && $p['home'] !== '' && $roh !== $soll . "\n" && is_dir($p['configdir'])
        && preg_match(gv_regeln()['topic'], trim($soll, '/#'))) {
        $tmp = $pfad . '.tmp.' . getmypid();
        if (@file_put_contents($tmp, $soll . "\n") === strlen($soll) + 1 && @chmod($tmp, 0644) && @rename($tmp, $pfad)) {
            gv_log('MQTT: Abo-Datei des Gateways gesetzt: ' . $soll . ' (' . $pfad . ').');
            $da = true;
        } else {
            @unlink($tmp);
            gv_log_gebremst('abo_datei', 'MQTT: die Abo-Datei ' . $pfad . ' liess sich nicht schreiben - unter Gateway V1 '
                . 'muss das Abo ' . $soll . ' von Hand eingetragen werden.');
        }
    }
    return array($pfad, $da);
}

/* ---------------- Farbe aus einer Loxone-Lichtsteuerung (loxfarbe, 0.9.40) ----------------
 * Ein Farbkreis einer Lichtsteuerung schickt ueber einen analogen virtuellen Ausgang EINE Zahl (gemessen 17.11.2026 am
 * Broker, Regeln/07 "Ein Farbkreis einer Lichtsteuerung schickt ueber einen virtuellen Ausgang eine Zahl"):
 *   RGB-Kreis       B*1000000 + G*1000 + R, jeder Kanal 0 bis 100 PROZENT (Rot 100, Gruen 100000, Weiss 100100100)
 *   Lumitech-Kreis  200000000 + Helligkeit*10000 + Kelvin (Kelvin auf vier Stellen gekappt: 16000 kommt als 9999)
 *   Aus             0
 * Das ist weder r*65536+g*256+b (Befehl farbe) noch Text. Der Befehl loxfarbe steht deshalb DANEBEN; farbe, kelvin,
 * hell, ein und aus behalten ihre Bedeutung. Ausgefuehrt wird er als die bestehenden Befehle hell + farbe bzw.
 * hell + kelvin (gv_befehl_annehmen(), mit Befehlsbremse und Warteschlange wie bisher), Aus als hell 0. Ab Werk aus
 * (Haken loxfarbe_ein). */

/** Groesster zulaessiger Wert: Lumitech, Helligkeit 100, Kelvin 9999. */
define('GV_LOXFARBE_MAX', 201009999);
/** Ab hier ist der Wert die Lumitech-Form. */
define('GV_LOXFARBE_LUMITECH', 200000000);

/**
 * Die Zahl einer Lichtsteuerung entschluesseln - rein: kein Netz, keine Datei, keine Konfiguration.
 * Angenommen werden eine ganze Zahl (int) oder eine Zeichenkette aus 1 bis 9 Ziffern; Leerzeichen, Vorzeichen, Komma,
 * Punkt und alles andere werden abgewiesen, nie zurechtgebogen. Alle Beanstandungen werden gesammelt (je Kanal eine).
 * Rueckgabe: array('ok' => bool, 'fehler' => Liste von Saetzen, 'art' => 'aus'|'rgb'|'lumitech'|'', 'hell' => 0..100,
 * 'r','g','b' => 0..255 (auf den groessten Kanal gestreckt), 'rp','gp','bp' => 0..100 (Prozent wie gesendet),
 * 'kelvin' => Zahl oder null, 'wert' => die gelesene Zahl oder null).
 */
function gv_loxfarbe_lesen($wert)
{
    $l = array('ok' => false, 'fehler' => array(), 'art' => '', 'hell' => 0, 'r' => 0, 'g' => 0, 'b' => 0,
               'rp' => 0, 'gp' => 0, 'bp' => 0, 'kelvin' => null, 'wert' => null);
    if (is_int($wert)) {
        $v = $wert;
        if ($v < 0) {
            $l['fehler'][] = 'Der Wert ist negativ; erlaubt sind 0 bis ' . GV_LOXFARBE_MAX . '.';
            return $l;
        }
    } elseif (is_string($wert)) {
        if ($wert === '') {
            $l['fehler'][] = 'Der Wert fehlt.';
            return $l;
        }
        if (preg_match('/^-[0-9]+\z/', $wert)) {
            $l['fehler'][] = 'Der Wert ist negativ; erlaubt sind 0 bis ' . GV_LOXFARBE_MAX . '.';
            return $l;
        }
        if (preg_match('/^-?[0-9]+[.,][0-9]+\z/', $wert)) {
            $l['fehler'][] = 'Der Wert ist keine ganze Zahl.';
            return $l;
        }
        if (!preg_match('/^[0-9]+\z/', $wert)) {
            $l['fehler'][] = 'Der Wert ist keine Zahl aus Ziffern.';
            return $l;
        }
        if (strlen($wert) > 9) {
            $l['fehler'][] = 'Der Wert liegt ueber ' . GV_LOXFARBE_MAX . '.';
            return $l;
        }
        $v = (int) $wert;
    } else {
        $l['fehler'][] = 'Der Wert ist keine ganze Zahl.';
        return $l;
    }
    $l['wert'] = $v;
    if ($v > GV_LOXFARBE_MAX) {
        $l['fehler'][] = 'Der Wert liegt ueber ' . GV_LOXFARBE_MAX . '.';
    }
    if ($v === 0) {
        $l['art'] = 'aus';
    } elseif ($v >= GV_LOXFARBE_LUMITECH) {
        $rest = $v - GV_LOXFARBE_LUMITECH;
        $h = intdiv($rest, 10000);
        $k = $rest % 10000;
        if ($h > 100) {
            $l['fehler'][] = 'Lumitech: Helligkeit ' . $h . ' liegt ueber 100.';
        }
        if ($h === 0) {
            $l['art'] = 'aus';
        } else {
            $l['art'] = 'lumitech';
            $l['hell'] = $h;
            $l['kelvin'] = $k;
        }
    } else {
        $rp = $v % 1000;
        $gp = intdiv($v, 1000) % 1000;
        $bp = intdiv($v, 1000000);
        foreach (array('Rot' => $rp, 'Gruen' => $gp, 'Blau' => $bp) as $kanal => $p) {
            if ($p > 100) {
                $l['fehler'][] = 'RGB: ' . $kanal . ' ' . $p . ' liegt ueber 100 Prozent.';
            }
        }
        $max = max($rp, $gp, $bp);
        $l['art'] = 'rgb';
        $l['rp'] = $rp;
        $l['gp'] = $gp;
        $l['bp'] = $bp;
        $l['hell'] = $max;
        /* Auf den groessten Kanal gestreckt, ganzzahlig gerundet (halbe Stufe nach oben): round(p / max * 255) ohne
         * Gleitkomma, damit 7.4 und 8.x dieselbe Stufe liefern. $max > 0, weil $v > 0 und jeder Kanal >= 0. */
        if ($max > 0) {
            $l['r'] = intdiv(2 * $rp * 255 + $max, 2 * $max);
            $l['g'] = intdiv(2 * $gp * 255 + $max, 2 * $max);
            $l['b'] = intdiv(2 * $bp * 255 + $max, 2 * $max);
        }
    }
    if ($l['fehler']) {
        $l['art'] = '';
        return $l;
    }
    $l['ok'] = true;
    return $l;
}

/** Ist loxfarbe ausgeschaltet (Haken "Farbe aus einer Lichtsteuerung annehmen", ab Werk aus)? EINE Stelle fuer
 *  Endpunkt und Bruecke. */
function gv_loxfarbe_gesperrt($cfg)
{
    return empty($cfg['loxfarbe_ein']);
}

/** Der Platzhalter fuer den Wert im Loxone-Befehl: fuer loxfarbe <v>, so gemessen am 17.11.2026 (Regeln/07, Befehl
 *  "publish farbtest/rgb <v>"); fuer jeden anderen Befehl $sonst. EINE Stelle fuer Vorlage und Reiter. */
function gv_loxfarbe_platzhalter($name, $sonst)
{
    return preg_match('#(^|/)loxfarbe\z#', (string) $name) ? '<v>' : $sonst;
}

/**
 * Aus einer entschluesselten Zahl die Auftraege mit den BESTEHENDEN Befehlen bauen. Reihenfolge: zuerst hell, dann
 * farbe bzw. kelvin - Helligkeit 1 schaltet eine ausgeschaltete H61A8 ein (gemessen 18.10.2026, README "Bekannte
 * Grenzen"), und manche Leuchten gehen erst mit einem Farbbefehl an; beides ist damit abgedeckt. Aus ist hell 0 (auf
 * LAN und Cloud "aus", gv_nachricht_bauen() und gv_befehl_cloud()); anders als "aus" macht hell 0 in der
 * Befehlsbremse den gemerkten Helligkeitswert ungueltig, so dass dieselbe Farbe nach dem Ausschalten wieder hinausgeht.
 * Kelvin wird gegen den eingestellten Bereich JEDER getroffenen Leuchte gehalten, wie kelvin es im Nachrichtenbau tut -
 * hier aber VOR dem Senden, damit nicht erst die Helligkeit hinausgeht. Eine unbekannte Leuchte meldet danach der
 * Dienst. Rueckgabe: array(Liste der Auftraege oder null, Liste der Beanstandungen).
 */
function gv_loxfarbe_auftraege(array $l, $geraet, $cfg)
{
    if (empty($l['ok'])) {
        return array(null, $l['fehler']);
    }
    if ($l['art'] === 'aus') {
        return array(array(array('aktion' => 'hell', 'wert' => 0)), array());
    }
    if ($l['art'] === 'rgb') {
        return array(array(array('aktion' => 'hell', 'wert' => (int) $l['hell']),
                           array('aktion' => 'farbe', 'r' => (int) $l['r'], 'g' => (int) $l['g'], 'b' => (int) $l['b'])),
                     array());
    }
    $fehler = array();
    $alle = gv_geraete($cfg);
    $ziele = ($geraet === 'alle') ? array_keys($alle) : (isset($alle[(int) $geraet]) ? array((int) $geraet) : array());
    foreach ($ziele as $nr) {
        $g = $alle[$nr];
        if ($l['kelvin'] < $g['kmin'] || $l['kelvin'] > $g['kmax']) {
            $fehler[] = sprintf('Geraet %d: %d K liegt ausserhalb des eingestellten Bereichs %d bis %d K.',
                $nr, $l['kelvin'], $g['kmin'], $g['kmax']);
        }
    }
    if ($fehler) {
        return array(null, $fehler);
    }
    return array(array(array('aktion' => 'hell', 'wert' => (int) $l['hell']),
                       array('aktion' => 'kelvin', 'wert' => (int) $l['kelvin'])), array());
}

/**
 * loxfarbe annehmen (aus gv_befehl_annehmen(), fuer Endpunkt und Bruecke). Reihenfolge: "Schreibende Befehle zulassen"
 * -> Haken loxfarbe_ein -> Wert entschluesseln -> Kelvinbereich -> je Auftrag gv_befehl_annehmen() (Dienst, Bremse,
 * Warteschlange wie bisher). Scheitert ein Auftrag, gehen die folgenden nicht hinaus. Rueckgabe wie
 * gv_befehl_annehmen(), dazu 'loxfarbe' (die Entschluesselung) und 'fehler' (Beanstandungen). Gruende:
 * LOXFARBE_AUS (403), LOXFARBE_WERT und KELVIN_AUSSERHALB (400); UNVERAENDERT nur, wenn jeder Auftrag gebremst war.
 */
function gv_loxfarbe_annehmen(array $befehl, $cfg, $quelle)
{
    $r = array('ok' => 0, 'grund' => '', 'http' => 200, 'unveraendert' => 0, 'seit' => 0, 'meldung' => '', 'teil' => 0,
               'loxfarbe' => null, 'fehler' => array());
    if (gv_befehl_gesperrt('loxfarbe', $cfg)) {
        $r['grund'] = 'STEUERUNG_AUS';
        $r['http'] = 403;
        return $r;
    }
    if (gv_loxfarbe_gesperrt($cfg)) {
        $r['grund'] = 'LOXFARBE_AUS';
        $r['http'] = 403;
        $r['meldung'] = 'Haken Farbe aus einer Lichtsteuerung annehmen ist aus (Reiter Einstellungen).';
        return $r;
    }
    $l = gv_loxfarbe_lesen(isset($befehl['wert']) ? $befehl['wert'] : '');
    $r['loxfarbe'] = $l;
    if (!$l['ok']) {
        $r['grund'] = 'LOXFARBE_WERT';
        $r['http'] = 400;
        $r['fehler'] = $l['fehler'];
        $r['meldung'] = implode(' ', $l['fehler']);
        return $r;
    }
    $geraet = isset($befehl['geraet']) ? $befehl['geraet'] : 1;
    list($auftraege, $fehler) = gv_loxfarbe_auftraege($l, $geraet, $cfg);
    if ($auftraege === null) {
        $r['grund'] = 'KELVIN_AUSSERHALB';
        $r['http'] = 400;
        $r['fehler'] = $fehler;
        $r['meldung'] = implode(' ', $fehler);
        return $r;
    }
    $teile = array();
    $alle_gebremst = true;
    foreach ($auftraege as $a) {
        $a['geraet'] = $geraet;
        $ri = gv_befehl_annehmen($a, $cfg, $quelle);
        $r['teil'] = ($r['teil'] || !empty($ri['teil'])) ? 1 : 0;
        $r['seit'] = max($r['seit'], (int) $ri['seit']);
        if (empty($ri['unveraendert'])) {
            $alle_gebremst = false;
        }
        $teile[] = $a['aktion'] . ': ' . ($ri['unveraendert'] ? 'unveraendert' : (string) $ri['meldung']);
        if ((int) $ri['ok'] !== 1) {
            $r['ok'] = (int) $ri['ok'];
            $r['grund'] = (string) $ri['grund'];
            $r['http'] = (int) $ri['http'];
            $r['meldung'] = implode(' | ', $teile);
            return $r;
        }
    }
    $r['ok'] = 1;
    $r['unveraendert'] = $alle_gebremst ? 1 : 0;
    $r['meldung'] = implode(' | ', $teile);
    return $r;
}

/**
 * Die Faelle der Selbstpruefung von gv_loxfarbe_lesen(): die am 17.11.2026 am Broker gemessenen Werte und Fehlfaelle.
 * Erwartung VORHER von Hand gerechnet: Kanal = round(Prozent / groesster Kanal * 255). Je Fall array(Bezeichnung,
 * Eingabe, Erwartung); Erwartung array('art', 'hell', 'hex', 'kelvin') oder array('fehler' => Zahl der Beanstandungen).
 */
function gv_loxfarbe_faelle()
{
    return array(
        array('RGB Rot hsv(0,100,100)', '100', array('rgb', 100, 'ff0000', null)),
        array('RGB Gruen hsv(120,100,100)', '100000', array('rgb', 100, '00ff00', null)),
        array('RGB Blau hsv(240,100,100)', '100000000', array('rgb', 100, '0000ff', null)),
        array('RGB Weiss hsv(0,0,100)', '100100100', array('rgb', 100, 'ffffff', null)),
        array('RGB Gelb hsv(60,100,100)', '100100', array('rgb', 100, 'ffff00', null)),
        array('RGB Rot halb hsv(0,100,50)', '50', array('rgb', 50, 'ff0000', null)),
        array('RGB hsv(30,80,45)', '9027045', array('rgb', 45, 'ff9933', null)),
        array('RGB hsv(200,90,73)', '73051007', array('rgb', 73, '18b2ff', null)),
        array('RGB temp(100,2700)', '34065100', array('rgb', 100, 'ffa657', null)),
        array('RGB temp(100,6500)', '98099100', array('rgb', 100, 'fffcfa', null)),
        array('Aus', '0', array('aus', 0, '', null)),
        array('Lumitech temp(100,2700)', '201002700', array('lumitech', 100, '', 2700)),
        array('Lumitech temp(100,6500)', '201006500', array('lumitech', 100, '', 6500)),
        array('Lumitech temp(50,4000)', '200504000', array('lumitech', 50, '', 4000)),
        array('Lumitech temp(100,1000)', '201001000', array('lumitech', 100, '', 1000)),
        array('Lumitech temp(100,16000) gekappt', '201009999', array('lumitech', 100, '', 9999)),
        array('Lumitech Helligkeit 0', '200002700', array('aus', 0, '', null)),
        array('als Zahl statt Text', 100, array('rgb', 100, 'ff0000', null)),
        array('negativ', '-1', array('fehler' => 1)),
        array('Rot 101', '101', array('fehler' => 1)),
        array('Weiss mit Rot 101', '100100101', array('fehler' => 1)),
        array('alle drei Kanaele 101', '101101101', array('fehler' => 3)),
        array('Blau 150 (zwischen RGB und Lumitech)', '150000000', array('fehler' => 1)),
        array('Lumitech Helligkeit 101', '201010000', array('fehler' => 2)),
        array('300000000', '300000000', array('fehler' => 2)),
        array('zehn Stellen', '1000000000', array('fehler' => 1)),
        array('Komma', '1.5', array('fehler' => 1)),
        array('Text', 'rot', array('fehler' => 1)),
        array('leer', '', array('fehler' => 1)),
        array('Leerzeichen davor', ' 100', array('fehler' => 1)),
        array('Zeilenumbruch dahinter', "100\n", array('fehler' => 1)),
        array('Feld', array('100'), array('fehler' => 1)),
    );
}

/** Die Selbstpruefung der Entschluesselung. Rueckgabe: array(Anzahl, Fehlschlaege, Liste der abweichenden Faelle). */
function gv_loxfarbe_selbsttest()
{
    $faelle = gv_loxfarbe_faelle();
    $fehl = array();
    foreach ($faelle as $f) {
        list($name, $eingabe, $soll) = $f;
        $l = gv_loxfarbe_lesen($eingabe);
        if (isset($soll['fehler'])) {
            $gut = !$l['ok'] && count($l['fehler']) === $soll['fehler'];
            $ist = $l['ok'] ? 'angenommen' : count($l['fehler']) . ' Beanstandung(en)';
        } else {
            $hex = $l['art'] === 'rgb' ? sprintf('%02x%02x%02x', $l['r'], $l['g'], $l['b']) : '';
            $gut = $l['ok'] && $l['art'] === $soll[0] && $l['hell'] === $soll[1] && $hex === $soll[2]
                && $l['kelvin'] === $soll[3];
            $ist = $l['ok'] ? $l['art'] . ' hell ' . $l['hell'] . ($hex !== '' ? ' ' . $hex : '')
                . ($l['kelvin'] !== null ? ' ' . $l['kelvin'] . ' K' : '') : implode(' ', $l['fehler']);
        }
        if (!$gut) {
            $fehl[] = $name . ' (' . $ist . ')';
        }
    }
    return array(count($faelle), count($fehl), $fehl);
}

/* ---------------- Befehlsbruecke ----------------
 * Die Bruecke ruft gv_befehl_annehmen() - dieselbe Funktion wie der Endpunkt webfrontend/html/index.php, mit
 * Quelle 'mqtt' (Entwurf gv 3.2). Die Token-Pruefung bleibt im Endpunkt; auf dem MQTT-Weg ersetzen sie die Anmeldung
 * am Broker und die beiden Haken ("Befehle ueber MQTT annehmen", "Schreibende Befehle zulassen"). */

/** Ist der Befehl wegen "Schreibende Befehle zulassen" gesperrt? EINE Stelle fuer Endpunkt und Bruecke. */
function gv_befehl_gesperrt($aktion, $cfg)
{
    return !in_array((string) $aktion, array('abruf', 'suche'), true) && empty($cfg['steuerung_ein']);
}

/**
 * Einen schaltenden Befehl annehmen und an den Dienst geben - aus webfrontend/html/index.php herausgezogen (bis 0.9.29
 * stand der Rumpf dort, Z. 252-405 nach der Parameterpruefung), Reihenfolge und Wirkung unveraendert: Haken
 * "Schreibende Befehle zulassen" (ausser abruf/suche) -> Dienst laeuft -> Befehlsbremse (Merker, gleicher Wert binnen
 * 60 s) -> gv_befehl_absetzen() -> Bremse merken bei 1. Die Bremse fuer denselben Wert gilt fuer beide Wege gemeinsam.
 * $quelle 'mqtt' (Befehlsbruecke) traegt nur 'quelle' => 'mqtt' in den Auftrag, damit das Protokoll des Dienstes
 * "(ueber MQTT)" schreibt; der HTTP-Weg legt denselben Auftrag ab wie bisher.
 * Rueckgabe array('ok' => 0|1|2, 'grund' => ''|STEUERUNG_AUS|DIENST_LAEUFT_NICHT|BREMSE_MERKER, 'http' => Code,
 * 'unveraendert' => 0|1, 'seit' => s, 'meldung' => Text des Dienstes, 'teil' => 0|1 seit 0.9.34: geraet=alle, nicht jede
 * Leuchte hat bestaetigt).
 */
function gv_befehl_annehmen(array $befehl, $cfg, $quelle = 'http')
{
    $aktion = isset($befehl['aktion']) ? (string) $befehl['aktion'] : '';
    /* 0.9.40: loxfarbe zerfaellt in hell + farbe bzw. hell + kelvin, jeder Teil laeuft wieder hier durch. */
    if ($aktion === 'loxfarbe') {
        return gv_loxfarbe_annehmen($befehl, $cfg, $quelle);
    }
    $r = array('ok' => 0, 'grund' => '', 'http' => 200, 'unveraendert' => 0, 'seit' => 0, 'meldung' => '', 'teil' => 0);
    if (gv_befehl_gesperrt($aktion, $cfg)) {
        $r['grund'] = 'STEUERUNG_AUS';
        $r['http'] = 403;
        return $r;
    }
    if (!gv_dienst_laeuft()) {
        $r['grund'] = 'DIENST_LAEUFT_NICHT';
        $r['http'] = 503;
        return $r;
    }
    $bremse = gv_bremse_pruefen($befehl, $cfg);
    if ($bremse['stand'] === 'merker') {
        gv_log_gebremst('bremse_merker', 'Die Merkerdatei der Befehlsbremse unter '
            . gv_paths()['datadir'] . ' laesst sich nicht oeffnen - ein, aus, hell, kelvin und farbe '
            . 'werden mit 503 abgewiesen, bis das behoben ist. Pruefen: Platz und Eigentuemer (loxberry).');
        $r['grund'] = 'BREMSE_MERKER';
        $r['http'] = 503;
        return $r;
    }
    if ($bremse['stand'] === 'gleich') {
        $r['ok'] = 1;
        $r['unveraendert'] = 1;
        $r['seit'] = (int) $bremse['seit'];
        return $r;
    }
    if ($quelle === 'mqtt') {
        $befehl['quelle'] = 'mqtt';
    }
    /* Nicht list(): nur eine Antwort des Dienstes traegt den dritten Wert, die Absagen davor nicht. */
    $gv_ab = gv_befehl_absetzen($befehl);
    $erg = $gv_ab[0];
    $meldung = $gv_ab[1];
    $r['teil'] = empty($gv_ab[2]) ? 0 : 1;
    if ($erg === 0) {
        $r['http'] = 500;
    }
    /* Gemerkt wird nur, was der Dienst bestaetigt hat (1), bei geraet=alle seit 0.9.34 nur, was ALLE bestaetigt haben
     * (gv_bremse_merken(), $teil). Scheitert das Schreiben, wirkt der Befehl trotzdem - aber das steht im Protokoll. */
    if (!($erg === 1 ? gv_bremse_merken($befehl, $cfg, $r['teil'] === 1) : gv_bremse_verwerfen($befehl, $cfg))) {
        gv_log_gebremst('bremse_schreiben', 'Die Merkerdatei der Befehlsbremse liess sich nicht schreiben - '
            . 'die Bremse erkennt den letzten Befehl nicht.');
    }
    $r['ok'] = (int) $erg;
    $r['meldung'] = (string) $meldung;
    return $r;
}

/** Ergebnis von gv_befehl_annehmen() fuer die Bruecke: array(ok, Grund der Quittung). UNVERAENDERT=1 ist angenommen;
 *  2 (eingereiht, der Dienst antwortete nicht in der Wartezeit) heisst OHNE_ANTWORT - der Befehl kann noch wirken
 *  (E11); eine Absage des Dienstes ohne Grundwort heisst ABGELEHNT, die Meldung steht im Protokoll des Dienstes. */
function gv_befehl_ergebnis(array $r)
{
    if ((int) $r['ok'] === 1) {
        return array(true, '');
    }
    if ((int) $r['ok'] === 2) {
        return array(false, 'OHNE_ANTWORT');
    }
    /* 0.9.40: die Gruende von loxfarbe tragen ihre Beanstandungen in die Quittung (die Bruecke kuerzt auf 120 Zeichen
     * ASCII, bb_grund_ascii()); alle anderen Gruende bleiben, wie sie waren. */
    if (in_array($r['grund'], array('LOXFARBE_AUS', 'LOXFARBE_WERT', 'KELVIN_AUSSERHALB'), true) && $r['meldung'] !== '') {
        return array(false, $r['grund'] . ': ' . $r['meldung']);
    }
    return array(false, $r['grund'] !== '' ? (string) $r['grund'] : 'ABGELEHNT');
}

/** Einstellungen fuer die Zuordnung (Entwurf gemeinsam 2.5): Praefix aus mqtt_topic, annehmen = Haken "Befehle ueber
 *  MQTT annehmen" UND MQTT an, eingreifend = der vorhandene zweite Haken "Schreibende Befehle zulassen" (E7). */
function gv_befehle_einstellungen()
{
    $c = gv_config(false);
    return array('praefix' => trim((string) $c['mqtt_topic'], '/'),
                 'annehmen' => !empty($c['befehle_mqtt_ein']) && !empty($c['mqtt_ein']),
                 'eingreifend' => !empty($c['steuerung_ein']),
                 'mqtt_ein' => !empty($c['mqtt_ein']));
}

/**
 * Die Befehlsbruecke als Bibliothek laden (BB_NUR_LADEN). Installiert liegt sie unter bin/plugins/<ordner>/, in einem
 * Arbeitsordner unter bin/ neben webfrontend/. Rueckgabe true, wenn bb_waechter() danach da ist.
 */
function gv_bruecke_laden()
{
    if (function_exists('bb_waechter')) {
        return true;
    }
    $p = gv_paths();
    $kand = array();
    if ($p['home'] !== '') {
        $kand[] = $p['bindir'] . '/befehlsbruecke.php';
    }
    $kand[] = dirname(dirname(__DIR__)) . '/bin/befehlsbruecke.php';
    foreach ($kand as $k) {
        if (is_file($k)) {
            if (!defined('BB_NUR_LADEN')) {
                define('BB_NUR_LADEN', true);
            }
            require_once $k;
            return function_exists('bb_waechter');
        }
    }
    return false;
}

/** Die Befehlsliste der Bruecke (bb_liste(): EINE Quelle fuer Reiter, Vorlage und Musterprojekt).
 *  Rueckgabe array(Liste oder null, Fehlertext). */
function gv_bruecke_liste()
{
    if (!gv_bruecke_laden()) {
        return array(null, gv_t('BEFEHL.T_NICHT_DA'));
    }
    list($z, $fehler) = bb_zuordnung_laden();
    if ($z === null) {
        return array(null, $fehler);
    }
    $GLOBALS['bb_zuordnung'] = $z;
    list($fehl) = bb_zuordnung_pruefen($z);
    if ($fehl) {
        return array(null, $fehl[0]);
    }
    return array(bb_liste($z, bb_einstellungen($z)), '');
}

/**
 * Die Bruecke sofort schalten (Reiter MQTT, nach dem Speichern; Bauart fer_bruecke_schalten()). Soll sie laufen:
 * befehlsbruecke.sh start (startet nur nach --soll, nie als root, nie waehrend eines Updates, nie zweimal). Soll sie
 * nicht laufen und laeuft sie: stop. Grund: der Waechter startet hoechstens alle 600 s neu (Neustart-Bremse der
 * Stammfassung). Rueckgabe array(rc oder null = nichts zu tun, 'start'|'stop'|'', Ausgabe).
 */
function gv_bruecke_schalten($cfg = null)
{
    if ($cfg === null) {
        $cfg = gv_config(false);
    }
    if (!gv_bruecke_laden()) {
        return array(1, '', gv_t('BEFEHL.T_NICHT_DA'));
    }
    $p = bb_pfade();
    if (!$p) {
        return array(null, '', '');
    }
    if (!empty($cfg['befehle_mqtt_ein']) && !empty($cfg['mqtt_ein'])) {
        list($rc, $aus) = bb_sh($p, 'start');
        return array($rc, 'start', $aus);
    }
    if (!bb_dienste()) {
        return array(null, '', '');
    }
    list($rc, $aus) = bb_sh($p, 'stop');
    return array($rc, 'stop', $aus);
}

/**
 * Lage der Bruecke fuer den Reiter Test und die Selbstpruefung (Bauart fer_bruecke_lage()). Gemessen wird das
 * Erzeugnis wie im Waechter: Dienst laeuft (argumentweise), zustand.json juenger als 180 s, Abo steht. Rueckgabe
 * array(true|false|null, Text) - null heisst "aus" (Haken) und zaehlt nicht als bestanden.
 */
function gv_bruecke_lage()
{
    if (!gv_bruecke_laden()) {
        return array(false, gv_t('BEFEHL.T_NICHT_DA'));
    }
    list($soll, $grund) = bb_soll_ermitteln();
    if ($soll === 1) {
        return array(null, gv_t('BEFEHL.T_AUS'));
    }
    if ($soll !== 0) {
        return array(false, sprintf(gv_t('BEFEHL.T_DEFEKT'), $grund));
    }
    $zu = bb_zustand_lesen();
    $pids = bb_dienste();
    $alter = (is_array($zu) && isset($zu['ts'])) ? time() - (int) $zu['ts'] : null;
    if ($pids && $alter !== null && $alter <= BB_WACHE_GRENZE && !empty($zu['abo'])) {
        $zl = (isset($zu['zaehler']) && is_array($zu['zaehler'])) ? $zu['zaehler'] : array();
        $txt = sprintf(gv_t('BEFEHL.T_LAEUFT'), implode(' ', $pids),
            is_string($zu['abo']) ? $zu['abo'] : trim((string) gv_config(false)['mqtt_topic'], '/') . '/befehl/#',
            isset($zl['angenommen']) ? (int) $zl['angenommen'] : 0, isset($zl['abgelehnt']) ? (int) $zl['abgelehnt'] : 0);
        $lz = isset($zu['letzter']) && is_array($zu['letzter']) ? $zu['letzter'] : null;
        if ($lz !== null && isset($lz['name'])) {
            $txt .= ' ' . sprintf(gv_t('BEFEHL.T_LETZTER'), (string) $lz['name'],
                isset($lz['ergebnis']) ? (string) $lz['ergebnis'] : '-',
                isset($lz['zeit']) ? max(0, time() - (int) $lz['zeit']) : 0);
        } else {
            $txt .= ' ' . gv_t('BEFEHL.T_KEINER');
        }
        return array(true, $txt);
    }
    $wie = !$pids ? 'kein Dienst' : ($alter === null ? 'kein Zustand' : ($alter > BB_WACHE_GRENZE
        ? 'Zustand ' . $alter . ' s alt' : 'ohne Abo' . (is_array($zu) && !empty($zu['fehler']) ? ': ' . $zu['fehler'] : '')));
    return array(false, sprintf(gv_t('BEFEHL.T_STEHT'), $wie));
}

/**
 * Die Text-Befehle der Bruecke (0.9.34): prueft die Nutzlast und baut den Auftrag ohne Geraet. Rueckgabe: Feld oder null.
 * szene_name und segment nach denselben Mustern wie der Endpunkt (webfrontend/html/index.php, name und segmente);
 * balken_farbe ist Prozent:RRGGBB, Prozent 0 bis 100 ohne fuehrende Null, und geht ueber das schon vorhandene hex von
 * balken in gv_nachricht_bauen(). {geraet}/balken bleibt gelb. Eine eigene Funktion, damit der Selbsttest die Formen ohne
 * Dienst und ohne Auftrag messen kann.
 */
function gv_mqtt_text_befehl($name, $w)
{
    $w = (string) $w;
    switch ((string) $name) {
        case 'szene_name':
            return preg_match('/^[A-Za-z0-9_]{1,40}\z/', $w) ? array('aktion' => 'szene', 'name' => $w) : null;
        case 'segment':
            return preg_match('/^[0-9a-fA-F:,\-]{1,300}\z/', $w)
                ? array('aktion' => 'segment', 'segmente' => $w, 'verfahren' => 'graffiti') : null;
        case 'balken_farbe':
            return preg_match('/^(100|[1-9]?[0-9]):([0-9a-fA-F]{6})\z/', $w, $m)
                ? array('aktion' => 'balken', 'wert' => (int) $m[1], 'hex' => $m[2]) : null;
    }
    return null;
}

/** Der feste Text eines Text-Befehls in der Vorlage "Govee MQTT-Befehle": ein Beispiel, das wirkt und zu aendern ist. */
function gv_mqtt_text_beispiel($name)
{
    if ($name === 'szene_name') {
        $k = array_keys(gv_szenen_alle(gv_config(false)));
        return $k ? (string) $k[0] : 'name';
    }
    return $name === 'segment' ? '1-3:ff0000,7:00ff00' : '40:00ff00';
}

/**
 * Die Pruefzeile befehle_zuordnung im Selbsttest (0.9.34): Laedt die Tabelle und laesst sie von der Bruecke pruefen, haelt
 * die Art der Befehle dagegen und misst die Formen der Text-Befehle. Schaltet nichts: gv_mqtt_text_befehl() baut nur den
 * Auftrag, die 'tun' der Tabelle werden nicht gerufen. Rueckgabe: array(ok, Text).
 */
function gv_selbsttest_zuordnung()
{
    list($l, $fehler) = gv_bruecke_liste();
    if ($l === null) {
        return array(false, (string) $fehler);
    }
    $art = array();
    $lf_bereich = null;
    foreach ($l['befehle'] as $b) {
        $art[$b['name']] = $b['art'];
        if ($b['name'] === '{geraet}/loxfarbe' && isset($b['min'], $b['max'])) {
            $lf_bereich = array($b['min'], $b['max']);
        }
    }
    /* 0.9.40: die Bruecke laesst genau 0 bis GV_LOXFARBE_MAX durch; die Kanaele prueft danach gv_loxfarbe_lesen(). */
    if ($lf_bereich !== array(0, GV_LOXFARBE_MAX)) {
        return array(false, '{geraet}/loxfarbe hat nicht den Bereich 0 bis ' . GV_LOXFARBE_MAX);
    }
    $soll = array('{geraet}/szene_name' => 'text', '{geraet}/segment' => 'text', '{geraet}/balken_farbe' => 'text',
                  '{geraet}/balken' => 'ganz', '{geraet}/szene' => 'ganz', '{geraet}/loxfarbe' => 'ganz');
    foreach ($soll as $n => $a) {
        if (!isset($art[$n]) || $art[$n] !== $a) {
            return array(false, $n . ' fehlt oder ist nicht ' . $a);
        }
    }
    $gut = array(array('szene_name', 'aurora_1'), array('segment', '1-3:ff0000,7:00ff00'), array('balken_farbe', '0:00ff00'),
                 array('balken_farbe', '100:FF0000'), array('balken_farbe', '40:00ff00'));
    $schlecht = array(array('szene_name', 'a b'), array('szene_name', 'a;b'), array('szene_name', str_repeat('a', 41)),
                      array('segment', '1-3:ff0000;'), array('segment', str_repeat('1', 301)),
                      array('balken_farbe', '101:00ff00'), array('balken_farbe', '40:00ff0'), array('balken_farbe', '40:00ff00:1'),
                      array('balken_farbe', '-1:00ff00'), array('balken_farbe', '040:00ff00'), array('balken_farbe', '40'),
                      array('balken_farbe', '40:gg0000'));
    foreach ($gut as $f) {
        if (gv_mqtt_text_befehl($f[0], $f[1]) === null) {
            return array(false, $f[0] . ' weist ' . $f[1] . ' ab');
        }
    }
    foreach ($schlecht as $f) {
        if (gv_mqtt_text_befehl($f[0], $f[1]) !== null) {
            return array(false, $f[0] . ' nimmt ' . $f[1] . ' an');
        }
    }
    return array(true, count($art) . ' Befehle, ' . count($gut) . ' gute und ' . count($schlecht) . ' falsche Formen');
}

/** Die Zeilen von befehlsbruecke.php --pruefen (Reiter Test), im Prozess. */
function gv_bruecke_pruefzeilen()
{
    if (!gv_bruecke_laden()) {
        return array();
    }
    ob_start();
    bb_pruefen();
    $aus = (string) ob_get_clean();
    return array_values(array_filter(explode("\n", $aus), 'strlen'));
}

/**
 * Vorlage "Govee MQTT-Befehle" je Leuchte (Entwurf gv 3.3, E18): eigener Ausgang an den UDP-Eingang des
 * MQTT-Gateways /dev/udp/<LoxBerry>/<Udpinport>; je Befehl der Zuordnung "Govee <Aktion> Geraet <N> (MQTT)" mit
 * "publish <praefix>/befehl/geraet<N>/<name> <v.0>" (schalten: Ein 1, Aus 0; abruf fest 1). bb_vorlage() erzeugt
 * Musterbefehle nicht (Brueckenbericht 6), deshalb baut die Linie sie selbst aus bb_liste() - EINE Quelle fuer Titel,
 * Themen und Art. Titel fest deutsch (Sprachregel), Kommentare aus der Sprachdatei. Szene nur ohne Cloud, Balken nur mit
 * Pixelzahl und ohne Cloud (wie die Vorlage ueber den LoxBerry, U9). Rueckgabe array(Name, Inhalt).
 */
function gv_vorlage_mqtt_befehle($nummer = 1)
{
    $g = gv_geraet($nummer);
    if ($g === null) {
        return array('', '');
    }
    list($l) = gv_bruecke_liste();
    if ($l === null) {
        return array('', '');
    }
    $host = gv_host(false);
    $port = (int) gv_mqtt_zustand()['udpport'];
    if ($port <= 0) {
        $port = 11884;
    }
    $cmds = array();
    foreach ($l['befehle'] as $b) {
        $name = (string) $b['name'];
        if (strpos($name, '{geraet}/') === 0) {
            $kurz = substr($name, 9);
            if (($kurz === 'szene' || $kurz === 'szene_name') && $g['art'] === 'cloud') {
                continue;
            }
            /* 0.9.34: segment und balken_farbe brauchen wie balken die Pixelzahl und den LAN-Weg. */
            if (in_array($kurz, array('balken', 'balken_farbe', 'segment'), true)
                && ((int) $g['pixel'] < 1 || $g['art'] === 'cloud')) {
                continue;
            }
            $thema = str_replace('{geraet}', 'geraet' . (int) $nummer, $b['thema']);
            $titel = preg_replace('/ \(MQTT\)\z/', " Ger\u{e4}t " . (int) $nummer . ' (MQTT)', $b['titel']);
        } else {
            $thema = $b['thema'];
            $titel = $b['titel'];
        }
        $c = array('title' => $titel, 'comment' => gv_klartext($b['kachel']));
        if ($b['art'] === 'schalter') {
            $c['on'] = 'publish ' . $thema . ' 1';
            $c['off'] = 'publish ' . $thema . ' 0';
            $c['analog'] = false;
        } elseif ($b['art'] === 'puls') {
            $c['on'] = 'publish ' . $thema . ' 1';
            $c['analog'] = false;
        } elseif ($b['art'] === 'text') {
            /* 0.9.34: Text geht nicht durch <v.0> (ein Analogwert); ein Befehl mit festem Text, das Beispiel ist zu aendern. */
            $c['on'] = 'publish ' . $thema . ' ' . gv_mqtt_text_beispiel(basename($name));
            $c['analog'] = false;
        } else {
            /* 0.9.40: loxfarbe mit <v> - so am 17.11.2026 gemessen (Regeln/07); die uebrigen Zahlen bleiben bei <v.0>. */
            $c['on'] = 'publish ' . $thema . ' ' . gv_loxfarbe_platzhalter($name, '<v.0>');
            $c['analog'] = true;
        }
        $cmds[] = $c;
    }
    return array(
        'VQ_GOVEE_' . preg_replace('/[^A-Za-z0-9_]/', '_', $g['name']) . '_MQTT.xml',
        gv_xml_virtual_out(array(
            'title'   => 'Govee MQTT-Befehle',
            'comment' => gv_klartext('LOX.EB_S5_VORLAGE'),
            'address' => '/dev/udp/' . $host . '/' . $port,
        ), $cmds),
    );
}

/** Die Fakten fuer den Healthcheck (gesund.php); schreibt nichts. Stumme Leuchten sind oft gewollt stromlos: Warnung. */
function gv_gesund_lage()
{
    $p = gv_paths();
    $c = gv_config(false);
    $leuchten = gv_geraete($c);
    $laeuft = gv_dienst_laeuft() === 1 || gv_dienst_pid() > 0;
    $alter = gv_dienst_lebenszeichen();
    $start = gesund_dateialter($p['datadir'] . '/dienst.pid');
    $b = array();
    if (!$leuchten) {
        $b[] = array(6, gv_t('GESUND.KEINE_LEUCHTE'));
    } else {
        $b[] = gesund_b_dienst(gv_dienst_soll() === 1, $laeuft);
    }
    if ($leuchten && $laeuft) {
        $b[] = gesund_b_alter('LEBEN', $alter, gv_altersgrenze($c), null, $start);
        $werte = gv_loxone();
        $stumm = array();
        foreach ($leuchten as $nr => $e) {
            if ($e['art'] === 'cloud' && empty($c['cloud_ein'])) { continue; }
            if (isset($werte['geraete'][$nr]['fehl']) && (int) $werte['geraete'][$nr]['fehl'] >= 3) { $stumm[] = $e['name']; }
        }
        $b[] = gesund_b_stumm($stumm);
        if (!empty($c['cloud_ein'])) {
            if (gv_geheim_holbar() !== null) {
                $b[] = array(3, gesund_t('KONFIG_FEHLT'));
            } elseif (trim((string) gv_geheim()['cloud_key']) === '') {
                $b[] = gesund_b_fehlt(array(gv_t('EINST.L_KEY')));
            } else {
                /* Waehrend einer Kontingentsperre wird nicht abgerufen: bis eine Frist nach ihrem Ende nur ein Hinweis. */
                $ts = (int) gv_cloud_liste()[1];
                $grenze = gv_altersgrenze($c, 'cloud');
                $k = gesund_b_alter('ABRUF', $ts > 0 ? max(0, time() - $ts) : -1, $grenze, null, $start);
                $hinweis = $k !== null && ($k[0] === 6 || time() - gv_cloud_sperre_lesen() <= $grenze);
                $b[] = $k === null ? null : array($hinweis ? 6 : 4, gv_t('TEST.F_CLOUD') . ': ' . $k[1]);
            }
        }
    }
    $mqtt = !empty($c['mqtt_ein']);
    return array('bereit' => (bool) $leuchten, 'befunde' => $b, 'gut' => gesund_gut('LEBEN', $alter),
        'mqtt' => $mqtt ? 'udp' : '', 'haken' => $mqtt ? gv_v2_haken_soll() : null);
}

/* ==================================================================
 * Sprache (Pflicht: Deutsch und Englisch)
 *
 * Englisch ist die Rueckfallebene, nicht Deutsch: wer eine dritte Sprache
 * eingestellt hat, versteht eher Englisch. Deshalb muss language_en.ini immer
 * vollstaendig sein.
 *
 * Die Wurzel kommt seit 0.9.21 aus gv_paths() (siehe gv_t()). Der Pfad wird
 * zweistufig gesucht:
 *   installiert: <home>/templates/plugins/<ordner>/lang
 *   Archiv:      <pluginwurzel>/templates/lang
 * ================================================================== */

function gv_sprache()
{
    $sprache = 'de';
    if (class_exists('LBSystem', false) && method_exists('LBSystem', 'lblanguage')) {
        $sprache = LBSystem::lblanguage();
    } elseif (getenv('LBLANG')) {
        $sprache = getenv('LBLANG');
    }
    $sprache = strtolower(substr((string) $sprache, 0, 2));
    return in_array($sprache, array('de', 'en'), true) ? $sprache : 'en';
}

function gv_t($schluessel)
{
    static $texte = null;
    if ($texte === null) {
        /* Dieselbe Wurzelregel wie gv_paths(), und die Wurzel kommt von
         * dort - damit bleibt auch ein Archiv unter einer echten Wurzel im
         * eigenen Ordner. Ohne festen Pfad (bis 0.9.19 '/home/loxberry/loxberry'
         * - lud die Sprachdatei eines fremden Baums, Fall B4 in
         * Pruefung-Govee-0.9.20/messe_h2.sh).
         *
         * Ohne Wurzel NICHTS ab der Laufwerkswurzel: bis 0.9.20 hiess das
         * '' . '/templates/plugins/html/lang', und was dort lag, galt vor den
         * eigenen Sprachdateien (in WSL gemessen, Pruefung-Govee-0.9.21,
         * Fall C1; dieselbe Stelle wie tb_t() in Spotpreis-Tibber 0.9.19). */
        $home = gv_paths()['home'];
        $ordner = basename(dirname(__FILE__));
        $pfad = $home !== '' ? $home . '/templates/plugins/' . $ordner . '/lang' : '';
        if ($pfad === '' || !is_dir($pfad)) {
            $pfad = dirname(dirname(dirname(__FILE__))) . '/templates/lang';
        }
        $texte = @parse_ini_file($pfad . '/language_' . gv_sprache() . '.ini', true, INI_SCANNER_RAW);
        if (!is_array($texte)) {
            $texte = array();
        }
        $rueck = @parse_ini_file($pfad . '/language_en.ini', true, INI_SCANNER_RAW);
        if (is_array($rueck)) {
            $texte = array_replace_recursive($rueck, $texte);
        }
        /* INI_SCANNER_RAW liefert die Werte samt der Anfuehrungszeichen
         * zurueck, in die sie in der Datei stehen muessen. Die gehoeren nicht
         * in die Ausgabe. */
        foreach ($texte as $ab => $paare) {
            if (!is_array($paare)) {
                continue;
            }
            foreach ($paare as $s => $w) {
                $texte[$ab][$s] = trim((string) $w, '"');
            }
        }
    }
    $teile = array_pad(explode('.', $schluessel, 2), 2, '');
    return isset($texte[$teile[0]][$teile[1]]) ? $texte[$teile[0]][$teile[1]] : $schluessel;
}


/** Die Schluessel der Sprachansagen in der Hauptkonfiguration. */
function gv_ansage_schluessel()
{
    return array('tts', 'ansage_regeln', 'ansage_haken', 'meldung', 'ansage_token_herkunft', 'ansage_aus_datei');
}

/** Die Vorgaben: nie gesetzt = ab Werk EIN. Ein gespeicherter Block bleibt, auch 'aus'. */
function gv_ansage_vorgaben()
{
    return array('tts' => ansage_werk_block(), 'ansage_regeln' => ansage_regeln_vorgaben(), 'ansage_haken' => array('geraet' => 0, 'konto' => 1), 'meldung' => meld_vorgaben(gv_meld_haken_vorgabe(), gv_meld_haken_vorgabe()), 'ansage_token_herkunft' => array(), 'ansage_aus_datei' => 0);
}

/** Der Satz, warum ein Schluessel der Sprachansagen nicht gilt (nie ein Wert); ohne Kennung des Moduls der allgemeine Satz. */
function gv_ansage_warum($k, $w)
{
    $g = '';
    if ($k === 'tts' && is_array($w)) { ansage_wert_pruefen(ansage_sicherung_bereinigen($w), $g, gv_ansage_modi()); }
    if ($k === 'ansage_regeln' && is_array($w)) { ansage_regeln_wert($w, $g); }
    if ($g === '') { return gv_t('ANSAGEPLUGIN.M_FEHL'); }
    $t = ansage_kennung_text($g, gv_ansage_k());
    return strpos($t, $k . '.') === 0 ? $t : $k . ': ' . $t;
}

/** Wertpruefung fuer die Sprachansagen: null = nicht meine Schluessel, sonst tauglich ja/nein. */
function gv_ansage_wert($k, $w)
{
    if (!in_array((string) $k, gv_ansage_schluessel(), true)) { return null; }
    if ((string) $k === 'meldung') { return !meld_block_pruefen($w, gv_ansage_anlaesse()); }     // 0.9.47
    $g = '';
    switch ((string) $k) {
        case 'tts':
            return is_array($w) && ansage_wert_pruefen($w, $g, gv_ansage_modi()) !== null;
        case 'ansage_regeln':
            return is_array($w) && ansage_regeln_wert($w, $g) !== null;
        case 'ansage_haken':
            if (!is_array($w)) { return false; }
            foreach ($w as $a => $v) {
                if (!array_key_exists($a, array('geraet' => 1, 'konto' => 1)) || !in_array($v, array(0, 1, '0', '1'), true)) { return false; }
            }
            return true;
        case 'ansage_token_herkunft':
            return is_array($w);
        case 'ansage_aus_datei':
            return in_array($w, array(0, 1, '0', '1'), true);
    }
    return false;
}

/** 0.9.34: Der Satz zu einer Kennung des Stamms, mit dem Feldnamen davor; ohne Kennung (kein Block): die Erwartung. */
function gv_ansage_grund($k, $kennung)
{
    $t = (string) $kennung !== '' ? ansage_kennung_text($kennung, gv_ansage_k()) : gv_t('EINST.SICH_W_OBJEKT');
    /* Eine Kennung UNTER|tts.port|... nennt das Feld schon. */
    return strpos($t, (string) $k . '.') === 0 ? $t : (string) $k . ': ' . $t;
}

/**
 * Die Hauptkonfiguration. Liegt eine ansage.json aus einer Probe vom 01.11., wird sie EINMAL uebernommen (Vermerk ansage_aus_datei) und bleibt liegen.
 */
function gv_ansage_cfg()
{
    $c = gv_config();
    if (empty($c['ansage_aus_datei'])) {
        $f = rtrim(gv_paths()['configdir'], '/') . '/ansage.json';
        if (is_file($f)) {
            $d = json_decode((string) @file_get_contents($f), true);
            if (is_array($d)) {
                foreach (array('tts', 'ansage_regeln', 'ansage_haken', 'ansage_token_herkunft') as $k) {
                    if (array_key_exists($k, $d) && gv_ansage_wert($k, $d[$k]) === true) { $c[$k] = $d[$k]; }
                }
            }
            $c['ansage_aus_datei'] = 1;
            gv_ansage_cfg_schreiben($c);
        }
    }
    return $c;
}

function gv_ansage_cfg_schreiben(array $cfg)
{
    return gv_config_speichern($cfg);
}

/** Die Ausgabearten dieser Linie. */
function gv_ansage_modi()
{
    return array_values(array_diff(ansage_modi(), array('audioserver')));
}

/** Der Block tts: gespeichert bleibt, auch 'aus'; ungueltig gilt als 'aus'. */
function gv_tts($cfg = null)
{
    if ($cfg === null) { $cfg = gv_ansage_cfg(); }
    return ansage_block_oder_aus(isset($cfg['tts']) ? $cfg['tts'] : ansage_werk_block(), gv_ansage_modi());
}

/** Der Kontext des Moduls. */
function gv_ansage_k()
{
    $d = gv_paths()['datadir'];
    return array(
        'port' => ansage_webport(ansage_lbhome() . '/config/system/general.json'),
        'home' => ansage_lbhome(),
        'kopf' => array('User-Agent: LoxBerry Govee'),
        'ordner' => @is_dir($d) ? $d : '',
        't' => function ($s) { return gv_t($s); },
        'werk' => ansage_werk_modus(),
    );
}

/** Die Anlaesse: Name => Beschriftung. */
function gv_ansage_anlaesse()
{
    return array('geraet' => gv_t('ANSAGEPLUGIN.L_GERAET'), 'konto' => gv_t('ANSAGEPLUGIN.L_KONTO'));
}

/** Ist der Haken dieses Anlasses gesetzt? Fehlt er, gilt die Vorgabe der Linie. */
/** 0.9.47: Will die Ansage ODER die Meldung an SignalBot diesen Anlass? So legt die Erkennung ihn fuer beide Wege hin;
 * gv_ansage_senden() trennt sie wieder (gv_meld_nur_ansage()). */
function gv_ansage_anlass_an($a, $cfg = null)
{
    if ($cfg === null) { $cfg = gv_ansage_cfg(); }
    return gv_ansage_anlass_sprache($a, $cfg) || meld_anlass_an(gv_meld_block($cfg), (string) $a);
}

/** Kaeme eine Meldung dieses Anlasses jetzt irgendwo an? */
function gv_ansage_hoerbar($a, $cfg = null)
{
    if ($cfg === null) { $cfg = gv_ansage_cfg(); }
    return meld_anlass_an(gv_meld_block($cfg), (string) $a)
        || (gv_ansage_anlass_sprache($a, $cfg) && ansage_hoerbar(gv_tts($cfg), gv_ansage_regeln($cfg), gv_ansage_k()));
}

/** Ist der Haken dieses Anlasses fuer die ANSAGE gesetzt? (bis 0.9.47 hiess das gv_ansage_anlass_an()) */
function gv_ansage_anlass_sprache($a, $cfg = null)
{
    if ($cfg === null) { $cfg = gv_ansage_cfg(); }
    $h = (isset($cfg['ansage_haken']) && is_array($cfg['ansage_haken'])) ? $cfg['ansage_haken'] : array();
    $v = array('geraet' => 0, 'konto' => 1);     // Hausherr 04.11.2026: der Leuchtenausfall ab Werk still, Leuchten sind oft gewollt stromlos
    return !empty(array_key_exists($a, $h) ? $h[$a] : (isset($v[$a]) ? $v[$a] : 0));
}

/** Die Eingaben nach einer Beanstandung bis zur naechsten Seite aufheben, nie ein Sprechtoken. */
function gv_ansage_eingaben($setzen = null)
{
    $f = gv_paths()['datadir'] . '/ansage_eingaben.json';
    if (is_array($setzen)) {
        if (!is_dir(dirname($f))) { @mkdir(dirname($f), 0775, true); }
        @file_put_contents($f, (string) json_encode($setzen));
        @chmod($f, 0600);
        return $setzen;
    }
    $d = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
    if (is_array($d) && $d) { @file_put_contents($f, '{}'); return $d; }
    return array();
}

/** Das Formular lesen und speichern: array(gelungen, Fehlertexte, Hinweise). */
function gv_ansage_post(array $post)
{
    $cfg = gv_ansage_cfg();
    $k = gv_ansage_k();
    $m = array();
    $b = array();
    $h = array();
    $neu = ansage_formular_lesen($post, gv_tts($cfg), $m, $b, array('modi' => gv_ansage_modi(), 'ziele' => true, 'token_vor_ort' => true, 'aus_gewinnt' => true), $k, $h);
    list($r, $hk) = ansage_regeln_formular($post, gv_ansage_regeln($cfg), gv_ansage_anlaesse(), $m, $b, $k);
    // 0.9.47: der Block 'Meldungen an SignalBot' (eine Beanstandung haelt das ganze Formular an, wie die Regeln)
    $meld = meld_formular_lesen($post, array_key_exists('meldung', $cfg) ? $cfg['meldung'] : null, gv_ansage_anlaesse(), $m, $b, gv_meld_k(), gv_meld_haken_vorgabe());
    if ($m) {
        $t = array();
        foreach ($m as $x) { $t[] = $x['text']; }
        $e = array('_bean' => array_values($b));
        foreach ($post as $n => $w) {
            if (strncmp((string) $n, 'tts_', 4) === 0 || strncmp((string) $n, 'ansage_', 7) === 0 || strncmp((string) $n, 'meld_', 5) === 0) {
                if ((string) $n !== 'tts_alexa_token' && (string) $n !== 'tts_google_token') { $e[$n] = $w; }
            }
        }
        gv_ansage_eingaben($e);
        return array(false, $t, array());
    }
    $cfg['tts'] = $neu;
    // 0.9.34: ein eingetipptes oder geloeschtes Sprechtoken ist nicht mehr vom Nachbarn; bis 0.9.33 ueberschrieb es der naechste Abgleich.
    $cfg['ansage_token_herkunft'] = ansage_token_herkunft_formular($post, isset($cfg['ansage_token_herkunft']) ? $cfg['ansage_token_herkunft'] : array());
    $cfg['ansage_regeln'] = $r;
    $cfg['ansage_haken'] = $hk;
    $cfg['meldung'] = $meld;
    $t = array();
    foreach ($h as $x) { $t[] = $x['text']; }
    return array(gv_ansage_cfg_schreiben($cfg), array(), $t);
}

/** Der Abschnitt im Reiter Einstellungen, eigenes Formular. $felder: die versteckten Felder (Formularmerkmal, Reiter). Nach einer Beanstandung traegt er das Eingetippte. */
function gv_ansage_form_html($felder)
{
    $cfg = gv_ansage_cfg();
    $k = gv_ansage_k();
    $e = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); };
    $ein = gv_ansage_eingaben();
    $bean = isset($ein['_bean']) && is_array($ein['_bean']) ? $ein['_bean'] : array();
    $h = array(
        'w' => function ($n, $g) use ($ein) { return (isset($ein[$n]) && is_string($ein[$n])) ? $ein[$n] : $g; },
        'm' => function ($n) use ($bean) { return in_array($n, $bean, true) ? ' class="sm-beanstandet"' : ''; },
        'c' => function ($n, $g) use ($ein) { return $ein ? !empty($ein[$n]) : (bool) $g; },
    );
    $o = array();
    $o[] = '<h2>' . $e(gv_t('ANSAGEPLUGIN.H')) . '</h2>';
    $o[] = '<form action="index.php" method="post" autocomplete="off">' . $felder;
    $o[] = ansage_formular_html(gv_tts($cfg), $h + array('modi' => gv_ansage_modi(), 'ziele' => true, 'ziele_post' => isset($ein['tts_ziel_art']) ? $ein : null), $k);
    $o[] = ansage_regeln_html(gv_ansage_regeln($cfg), (isset($cfg['ansage_haken']) && is_array($cfg['ansage_haken']) ? $cfg['ansage_haken'] : array()) + array('geraet' => 0, 'konto' => 1), gv_ansage_anlaesse(), $h + array('token_vor_ort' => true), $k);
    // 0.9.47: Statusmeldungen an SignalBot (gemeinsames Modul meldung.php), im selben Formular
    $o[] = '<h3>' . $e(gv_t('SIGNALMELDUNG.TITEL')) . '</h3>';
    $o[] = meld_formular_html(gv_meld_block($cfg), gv_ansage_anlaesse(), $h, gv_meld_k());
    list(, $meld_lage) = meld_pruefzeile(gv_meld_block($cfg), gv_meld_bean($cfg), gv_meld_k());
    $o[] = '<div class="sm-hilfe">' . $e(gv_t('SIGNALMELDUNG.F_TEST') . ' ' . $meld_lage) . '</div>';
    $o[] = '<div class="sm-knopfreihe"><button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="ansage_speichern" value="1">' . $e(gv_t('ANSAGEPLUGIN.K_SPEICHERN')) . '</button>';
    $o[] = '<button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="ansage_test" value="1">' . $e(gv_t('ANSAGEPLUGIN.K_TEST')) . '</button>';
    $o[] = '<button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="meld_test" value="1">' . $e(gv_t('SIGNALMELDUNG.K_TEST')) . '</button>';
    // 0.9.34: je Ziel ein Knopf (Bauart Bewaesserung); im selben Formular, das Merkmal fmt reist also mit. Ohne weitere Ziele nichts.
    $o[] = ansage_testknoepfe_html(gv_tts($cfg), $k, array('klasse' => 'sm-btn sm-b-aktion')) . '</div>';
    $o[] = '</form>';
    $o[] = gv_ansage_lage_html($cfg);
    return implode("\n", $o) . "\n";
}

/** Die Testansage (der Knopf spricht immer). Rueckgabe: array(gesendet, Grund). */
function gv_ansage_test()
{
    $k = gv_ansage_k();
    gv_ansage_token_pflegen();
    // 0.9.34: ansage_test_ziel=n spricht nur dieses Ziel; eine unbrauchbare Nummer spricht nichts (Bauart Bewaesserung).
    $gv_hat_ziel = isset($_POST['ansage_test_ziel']);
    $gv_nur = $gv_hat_ziel ? ansage_test_ziel($_POST) : 0;
    if ($gv_hat_ziel && $gv_nur === 0) {
        $r = array('stand' => 0, 'kennung' => 'ZIEL_UNBEKANNT|-', 'art' => '-', 'http' => 0, 'zeile' => '', 'zeichen' => 0);
    } else {
        $r = ansage_testansage(gv_ansage_vor_ort(), $k, $gv_nur);
    }
    gv_log('Testansage' . ($gv_nur >= 1 ? ' an Ziel ' . $gv_nur : '') . ': ' . ansage_kurz($r));
    return array($r['stand'] === 1, $r['stand'] === 1 ? '' : ansage_kennung_text($r['kennung'], $k));
}

/* ---------------- Sprachansagen: Regeln aus dem Stamm (0.9.32, Welle S7, Stamm sprachausgabe.php 1.4.0) ----------------
 *
 * Nachtruhe, Sperre und Schalter "Ansagen aus" stehen im Stamm. Ab Werk EIN: ansage_werk_block() in den Vorgaben, also nur fuer einen
 * nie gespeicherten Block; ein gespeicherter bleibt, auch 'aus'. Ein Minutenlauf und ein Dienst sprechen nie selbst: Sie legen den Anlass
 * in <Daten>/ansage_warte.json, ein abgekoppelter Sender (php -r, eigene Sperre) spricht und wartet auf die Lautsprecher.
 */

/** So alt darf ein wartender Anlass werden (nach einem Update oder Hang wird nichts Aufgestautes angesagt). */
if (!defined('GV_ANSAGE_HOECHSTALTER')) { define('GV_ANSAGE_HOECHSTALTER', 600); }

/** Die Regeln: gespeichert und gueltig, sonst aus einer alten Einstellung dieser Linie, sonst die Vorgabe (mit Nachtruhe). */
function gv_ansage_regeln($cfg = null)
{
    if ($cfg === null) { $cfg = gv_ansage_cfg(); }
    $g = '';
    if (!empty($cfg['ansage_regeln'])) {
        $r = ansage_regeln_wert($cfg['ansage_regeln'], $g);
        return $r === null ? ansage_regeln_vorgaben() : $r;
    }
    $r = ansage_regeln_vorgaben();
    $p = ansage_regeln_wert($r, $g);
    return $p === null ? ansage_regeln_vorgaben() : $p;
}

/** Die Warteliste unter einer Dateisperre aendern: $fn(Liste) -> array(neue Liste, Ergebnis). */
function gv_ansage_warte($fn)
{
    $d = gv_paths()['datadir'];
    if (!is_dir($d)) { @mkdir($d, 0775, true); }
    $h = meld_auf($d . '/ansage_warte.json');
    if ($h === null) { return null; }
    $alt = json_decode((string) stream_get_contents($h), true);
    list($neu, $erg) = call_user_func($fn, is_array($alt) ? $alt : array());
    meld_fuellen($h, $neu);
    fclose($h);
    return $erg;
}

/**
 * Anlaesse hinlegen und den Sender starten; wartet auf nichts. $l: Eintraege fuer ansage_regel_sprechen() (schluessel, text, dringend,
 * sperre_min, nur_nach). Die Schale schliesst vor dem exec jede Deskriptor-Nummer ueber 2, sonst erbte der Sender die Sperren des Rufers.
 */
function gv_ansage_legen(array $l, $jetzt = null)
{
    if (!$l) { return 'nichts'; }
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    gv_ansage_warte(function ($alt) use ($l, $jetzt) {
        foreach ($l as $e) { $alt[] = $e + array('zeit' => $jetzt); }
        return array(array_slice($alt, -50), null);
    });
    $php = (defined('PHP_BINARY') && PHP_BINARY !== '' && is_executable(PHP_BINARY) && stripos(basename(PHP_BINARY), 'php') === 0 && stripos(basename(PHP_BINARY), 'fpm') === false) ? PHP_BINARY : 'php';
    $befehl = 'for f in /proc/$$/fd/*; do n=${f##*/}; [ "$n" -gt 2 ] 2>/dev/null && eval "exec $n>&-"; done; '
            . 'exec ' . escapeshellarg($php) . ' -r ' . escapeshellarg('chdir(dirname($argv[1])); $_SERVER["SCRIPT_FILENAME"] = $_SERVER["PHP_SELF"] = $argv[1]; require $argv[1]; gv_ansage_senden();') . ' -- ' . escapeshellarg(__FILE__);
    $aus = array();
    $rc = 1;
    @exec('bash -c ' . escapeshellarg($befehl) . ' </dev/null >/dev/null 2>&1 &', $aus, $rc);
    return $rc === 0 ? 'gestartet' : 'kein_start';
}

/** Das Sprechtoken aus Alexa-NG und Chromecast4lox uebernehmen (Stamm 1.3.1). Schreibt NUR bei einer Aenderung, nennt nie das Token. */
function gv_ansage_token_pflegen($cfg = null)
{
    if ($cfg === null) { $cfg = gv_ansage_cfg(); }
    list($neu, $her2, $g) = ansage_token_abgleich(gv_tts($cfg), isset($cfg['ansage_token_herkunft']) ? $cfg['ansage_token_herkunft'] : array(), gv_ansage_k());
    if (!$g) { return false; }
    $cfg = gv_ansage_cfg();
    $cfg['tts'] = $neu;
    $cfg['ansage_token_herkunft'] = $her2;
    if (!gv_ansage_cfg_schreiben($cfg)) { return false; }
    gv_log('Ansage: Sprechtoken uebernommen (' . implode(', ', $g) . ').');
    return true;
}

/** Der Block fuer Testansage und Pruefzeile: uebernommene Token aufgeloest. Nur im Speicher. */
function gv_ansage_vor_ort($cfg = null)
{
    if ($cfg === null) { $cfg = gv_ansage_cfg(); }
    return ansage_token_fuer_lauf(gv_tts($cfg), isset($cfg['ansage_token_herkunft']) ? $cfg['ansage_token_herkunft'] : array(), gv_ansage_k());
}

/** Der Block fuer die Pruefzeile: nur die eingerichteten Ziele; ist keines eingerichtet, sagt die Zeile "aus" statt eines Kreuzes. */
function gv_ansage_pruefblock($cfg = null)
{
    if ($cfg === null) { $cfg = gv_ansage_cfg(); }
    $t = gv_tts($cfg);
    if ($t['mode'] === 'aus') { return $t; }
    list($b) = ansage_ziele_bereit(gv_ansage_vor_ort($cfg), gv_ansage_k());
    if ($b === null) { $t['mode'] = 'aus'; return $t; }
    return $b;
}

/** Die Lage im Reiter Test: Ziele, Nachtruhe, Schalter. Nur im geoeffneten Reiter (der Schalter fragt den Broker). */
function gv_ansage_lage_html($cfg = null)
{
    if ($cfg === null) { $cfg = gv_ansage_cfg(); }
    $k = gv_ansage_k();
    $o = array();
    foreach (ansage_regel_lage(gv_tts($cfg), gv_ansage_regeln($cfg), $k, true) as $z) {
        $o[] = '<div class="sm-hilfe">' . htmlspecialchars((string) $z[1], ENT_QUOTES, 'UTF-8') . '</div>';
    }
    return implode("\n", $o) . "\n";
}

/** Die Felder der Regeln fuer die Einmalmeldung (X-2). */
function gv_ansage_regel_felder(array $anlaesse = array())
{
    return ansage_regeln_x2_felder($anlaesse);
}

/**
 * Im Vorgang sprechen, wo der Rufer das Ergebnis braucht (Antwort an Loxone, Befehl): Regeln aus dem Stamm mit "dringend, ohne Sperre" - es zaehlt nur der Schalter.
 * Schalter gesetzt: stand -1, Kennung SCHALTER. Nichts bereit oder Original-Audioserver: wie bisher ansage_sprechen(), damit die Antwort sagt, was fehlt.
 */
function gv_ansage_direkt($text, array $e = array(), $tts = null)
{
    $conf = gv_ansage_cfg();
    $k = gv_ansage_k();
    $t = $tts === null ? gv_tts($conf) : $tts;
    $a = ansage_regel_sprechen(array($e + array('schluessel' => 'direkt', 'text' => (string) $text, 'dringend' => true, 'sperre_min' => 0)), $t, gv_ansage_regeln($conf), $k);
    if ($a['r'] !== null) { return $a['r']; }
    if ($a['regel'] === 'SCHALTER') {
        return array('stand' => -1, 'kennung' => 'SCHALTER', 'art' => isset($t['mode']) ? (string) $t['mode'] : '-', 'http' => 0, 'zeile' => '', 'zeichen' => 0);
    }
    return ansage_sprechen((string) $text, $t, $k);
}

/**
 * Der Sender: eigene Sperre, nimmt die Warteliste und spricht nach den Regeln. "aus" und "kein Ziel eingerichtet" hinterlassen keine Zeile;
 * ein gescheitertes Ziel genau eine je Aenderung (ab Werk EIN darf kein Protokoll vollaufen). Text und Token stehen nie im Protokoll.
 */
function gv_ansage_senden($jetzt = null, $noch = 20)
{
    $d = gv_paths()['datadir'];
    if (!is_dir($d)) { @mkdir($d, 0775, true); }
    $fh = @fopen(meld_ort($d . '/ansage_senden.lock'), 'c');
    if ($fh === false || !flock($fh, LOCK_EX | LOCK_NB)) { return 'laeuft'; }
    $erg = 'nichts';
    $l = gv_ansage_warte(function ($alt) { return array(array(), $alt); });
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    $frisch = array();
    foreach (is_array($l) ? $l : array() as $e) {
        if (is_array($e) && isset($e['zeit']) && $jetzt - (int) $e['zeit'] <= GV_ANSAGE_HOECHSTALTER) { $frisch[] = $e; }
    }
    $frisch = meld_ueberholt($frisch);
    if ($frisch) {
        $conf = gv_ansage_cfg();
        gv_ansage_token_pflegen($conf);
        $conf = gv_ansage_cfg();
        gv_meld_senden($frisch, $conf);     // 0.9.47: dieselben Anlaesse an SignalBot (eigene Haken)
        $frisch = gv_meld_nur_ansage($frisch, $conf);     // die Ansage nur mit ihrem eigenen Haken
        $a = ansage_regel_sprechen($frisch, gv_tts($conf), gv_ansage_regeln($conf), gv_ansage_k());
        $erg = $a['regel'] !== '' ? $a['regel'] : 'gesprochen';
        if ($a['r'] !== null) {
            $merk = $d . '/ansage_lage.txt';
            $lage = $a['r']['stand'] === 1 ? 'gesprochen' : ansage_kurz($a['r']);
            if ($a['r']['stand'] === 1 || (string) @file_get_contents($merk) !== $lage) { gv_log('Ansage: ' . ansage_regel_kurz($a)); }
            @file_put_contents($merk, $lage);
        } elseif (!in_array($a['regel'], array('AUS', 'KEIN_ZIEL', 'KEIN_TEXT'), true)) {     // KEIN_TEXT: alles war nur fuer SignalBot
            gv_log('Ansage entfaellt: ' . ansage_regel_kurz($a));
        }
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    // was waehrend des Sendens dazukam, traf auf die Sperre
    if ($noch > 0 && gv_ansage_warte(function ($alt) { return array($alt, count($alt)); })) { gv_ansage_senden($jetzt, $noch - 1); }
    return $erg;
}

/**
 * Die Flanke eines Anlasses (0.9.32). Merker <Daten>/ansage_flanke.json, unter Dateisperre; er ueberlebt einen Neustart des Dienstes.
 * Der erste Lauf schweigt: Was schon gestoert war, als die Linie zum ersten Mal hinsah, sagt sie nicht an und meldet auch keine Rueckkehr.
 * Nur der Eintritt spricht, nach $frist Sekunden Dauer; die Rueckkehr nur, wenn der Eintritt gesprochen hat. Ein abgewaehlter Haken setzt still zurueck: Was beim Einschalten noch gestoert ist, kommt nach der Frist einmal.
 * $name: der Name, den der Nutzer vergeben hat, nur im Satz, nie im Protokoll; Kennungen, Adressen und Seriennummern gehoeren nicht hierher.
 * Rueckgabe: nichts, erster_lauf oder das Ergebnis von <px>_ansage_legen().
 */
function gv_ansage_flanke($anlass, $gestoert, $name = '', $frist = 0, $jetzt = null, $luecke = 600, $ab = 0, $satz = '')
{
    $l = array('geraet' => array('geraet', 'SATZ_GERAET', 'SATZ_GERAET_WIEDER', 0), 'konto' => array('konto', 'SATZ_KONTO', 'SATZ_KONTO_WIEDER', 0));
    if (!isset($l[$anlass])) { return 'unbekannt'; }
    if (!function_exists('meld_flanke')) { return 'nichts'; }
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    $roh = trim((string) $name);     // der Merker haengt am ganzen Namen, nur der Satz am gesprochenen
    $name = trim((string) preg_replace('/[^\p{L}\p{N} .,:!?\-]/u', ' ', $roh));
    $sch = $anlass . ($roh !== '' ? '|' . substr(md5($roh), 0, 8) : '');
    $d = gv_paths()['datadir'];
    if (!is_dir($d)) { @mkdir($d, 0775, true); }
    $da = is_file($d . '/ansage_flanke.json') || is_file(meld_merker_ersatz($d . '/ansage_flanke.json'));
    $h = meld_auf($d . '/ansage_flanke.json');
    if ($h === null) { return 'nichts'; }
    $m = json_decode((string) stream_get_contents($h), true);
    $m = is_array($m) ? $m : array();
    $e = (isset($m[$sch]) && is_array($m[$sch]) && isset($m[$sch]['z'], $m[$sch]['s'], $m[$sch]['g'])) ? $m[$sch] : null;
    if ($e === null && $da) { $e = array('z' => 0, 's' => $jetzt, 'g' => 0); }     // nur der allererste Lauf der Linie schweigt
    $a = $l[$anlass][0];
    $seit = !$gestoert ? 0 : (!empty($m[$sch]['b']) ? min($jetzt, (int) $m[$sch]['b']) : ($e !== null && (int) $e['z'] === 1 ? (int) $e['s'] : $jetzt));
    if ($gestoert && !gv_ansage_hoerbar($a) && !($e !== null && (int) $e['g'] === 1 && gv_ansage_anlass_an($a)
            && ansage_gesprochen($sch, $e['s'], gv_tts(gv_ansage_cfg()), gv_ansage_k()))) { $gestoert = null; }     // ohne Weg still zurueck, ausser sie ist schon angesagt
    list($e, $tat) = meld_flanke($e, $gestoert, $frist, $jetzt, $luecke, $ab);
    unset($e['b']);
    if ($seit > 0) { $e['b'] = $seit; }     // gestoert seit, auch wenn es niemand hoert: fuer den Healthcheck
    if ($tat === 'wieder' && $l[$anlass][2] === '') { $tat = 'nichts'; }
    if (!isset($m[$sch]) || $m[$sch] !== $e) {     // nur bei einer Aenderung schreiben: Dienste rufen das im Takt
        $m[$sch] = $e;
        meld_fuellen($h, $m);
    }
    fclose($h);
    $weg = gv_meld_nachholen($sch, $tat === 'stoerung' ? 2 : ((int) $e['z'] === 1 && (int) $e['g'] === 1 ? 1 : 0), $jetzt);
    if ($weg !== '') { $tat = 'stoerung'; }
    if ($tat !== 'stoerung' && $tat !== 'wieder') { return $tat; }
    $satz = gv_t('ANSAGEPLUGIN.' . ($tat !== 'stoerung' ? $l[$anlass][2] : ($satz !== '' ? $satz : $l[$anlass][1])));
    if (strpos($satz, '%s') !== false) { $satz = sprintf($satz, $name); }
    $ein = array('schluessel' => $tat === 'stoerung' ? $sch : 'wieder|' . $sch, 'text' => $satz);
    if ($tat === 'wieder') { $ein['nur_nach'] = $sch; }
    if ($weg !== '') { $ein['weg'] = $weg; }
    if ($tat === 'stoerung' && $l[$anlass][3]) { $ein['dringend'] = true; }
    gv_ansage_token_pflegen();
    return gv_ansage_legen(array($ein));
}

/** Dienst angehalten: alle Flanken still zuruecksetzen. */
function gv_ansage_still()
{
    return function_exists('meld_flanken_still') ? meld_flanken_still(gv_paths()['datadir'] . '/ansage_flanke.json') : 0;
}

/** Fiel eine Stoerung in die Sperre und haelt sie an: die Wege, auf denen sie jetzt noch einmal zu legen ist (meld_nachholen()). */
function gv_meld_nachholen($s, $stand, $jetzt)
{
    if (!function_exists('meld_nachholen')) { return ''; }
    $d = gv_paths()['datadir'];
    return meld_nachholen($s, $stand, $jetzt, $d, function () use ($d, $s) {
        $c = gv_ansage_cfg();
        $a = strtok($s, '|');
        return array('block' => gv_meld_block($c), 'm' => gv_meld_block($c)['sperre_min'], 'a' => gv_ansage_regeln($c)['sperre_min'], 'ordner' => $d,
            'ansage' => gv_ansage_anlass_sprache($a, $c) && ansage_hoerbar(gv_tts($c), gv_ansage_regeln($c), gv_ansage_k()));
    });
}

/**
 * 0.9.42: Die Beschreibung dieser Linie fuer das gemeinsame Sicherungsmodul (sicherung.php, Auftrag des Hausherrn
 * 12.11.2026, Umbau 18.11.2026: "Ja, umbauen"). Bis 0.9.41 stand hier eine eigene Lesefunktion
 * (gv_sicherung_lesen()): ein unbekannter Schluessel oben oder ein unbekanntes Feld in einem Geraet oder einer Szene
 * wies die ganze Datei ab, eine Datei ohne jeden Kopf wurde gelesen wie eine eigene, und es gab keinen Haken.
 *
 * Kennzeichen: 0.9.22 bis 0.9.41 schrieben _plugin = "Govee (<Ordner>)" (gemessen 18.11.2026 an den Archiven 0.9.10
 * bis 0.9.41: 0.9.10 bis 0.9.21 ohne jeden Kopf). Das traegt Leerzeichen und Klammern und ist keine Namensform, die das
 * Modul als Kennzeichen annimmt; es haengt zudem am Ordner der Anlage. Neu ist der Name des Repositorys,
 * LoxBerry-Plugin-Govee; die bisherige Form gilt ueber ein Muster weiter als eigene Sicherung (Bauart Audioserver-NG).
 * Eine Sicherung ganz ohne Kopf (0.9.10 bis 0.9.21) wird abgewiesen (Regel 1 des Moduls, Entscheidung des Hausherrn
 * 12.11.2026 "Ja, abweisen"); bis 0.9.41 wurde sie gelesen.
 *
 * Inhalt: alle Schluessel von gv_vorgaben() samt Aktionstoken, dazu der Cloud-Schluessel als Teil "cloud_key" - oben,
 * flach, wie seit 0.9.22; er geht nicht in govee.json, sondern in geheim.json (0600, gv_cloud_schluessel_teil()).
 * Nie darin: die Sprechtoken im Block tts ('sichern' => ansage_sicherung_bereinigen) und die Vermerke
 * ansage_token_herkunft und ansage_aus_datei ('nie_aus_datei'); der Formulartoken steht nicht in der Konfiguration.
 * Fehlen darf, was aeltere Fassungen mit Kopf nicht kannten: befehle_mqtt_ein (seit 0.9.30), loxfarbe_ein (seit
 * 0.9.40), tts, ansage_regeln und ansage_haken (seit 0.9.32) - dann bleibt der geltende Wert und wird genannt (Regel 6,
 * Entscheidung des Hausherrn 12.11.2026 "Ja, behalten"; bis 0.9.41 gingen die beiden Haken auf die Werkseinstellung).
 * Geraete und Szenen sind Listen ohne Zuordnungsschluessel: ein leeres Feld in einem Eintrag bleibt leer (Regel 3 greift
 * dort nicht). Jeder Wert geht durch gv_sicherung_wert_pruefen() bzw. gv_ansage_wert(), wie bisher.
 */
function gv_sicherung_beschreibung()
{
    $p = gv_paths();
    $tts = array_merge(array_keys(ansage_werk_block()), ansage_geheim());
    $tts_knoten = in_array('ziele', $tts, true)
        ? array('ziele' => sicherung_liste(array('art', 'wo', 'laut', 'sprache', 'ein'))) : array();
    $schluessel = array(
        'geraete' => sicherung_liste(array('name', 'art', 'ip', 'sku', 'device', 'pt', 'nr', 'pixel', 'kmin', 'kmax')),
        'szenen'  => sicherung_liste(array('schluessel', 'name', 'sku', 'cmd')),
        'tts' => sicherung_block($tts, $tts_knoten) + array('fehlt' => 'behalten', 'sichern' => 'ansage_sicherung_bereinigen'),
        'ansage_regeln' => sicherung_block(array_keys(ansage_regeln_vorgaben())) + array('fehlt' => 'behalten'),
        'ansage_haken' => sicherung_block(array('geraet', 'konto')) + array('fehlt' => 'behalten'),
        'meldung'      => meld_sicherung_knoten(gv_ansage_anlaesse(), gv_meld_k()),     // 0.9.47
        'schaubild'    => schaubild_sicherung_knoten(array('t' => 'gv_t')),
    );
    foreach (gv_spaet_schluessel() as $s) {
        $schluessel[$s] = array('fehlt' => 'behalten');
    }
    return array(
        'kennzeichen' => 'LoxBerry-Plugin-Govee',
        'kennzeichen_frueher_muster' => '/^Govee \([A-Za-z0-9_.\-]{1,64}\)\z/',
        'hinweis' => gv_klartext('EINST.SICH_KOPF_HINWEIS'),
        'fassung' => 'gv_fassung',
        'vorgaben' => gv_vorgaben(),
        'schluessel' => $schluessel,
        'nie_aus_datei' => array('ansage_token_herkunft', 'ansage_aus_datei'),
        'teile' => array('cloud_key' => 'gv_cloud_schluessel_teil'),
        /* Modul 1.2.10, Regel 20: der geltende Stand des Teils cloud_key - ein leerer Wert in der Datei laesst den
         * hinterlegten Schluessel stehen, und das Modul nennt ihn wie jeden leer behaltenen Namen. */
        'teile_jetzt' => array('cloud_key' => 'gv_cloud_schluessel_jetzt'),
        'pruefen' => 'gv_sicherung_pruefen',
        'vorbehandeln' => 'gv_sicherung_vorbehandeln',
        'jetzt' => function () { return gv_config(); },
        'vorbereiten' => function ($neu) {
            /* Wie bis 0.9.41: nach dem Zurueckspielen gilt eine alte ansage.json als uebernommen (gv_ansage_cfg()).
             * Die Herkunft der Sprechtoken behaelt das Modul selbst ('nie_aus_datei', Modul 1.2.1). */
            $neu['ansage_aus_datei'] = 1;
            return $neu;
        },
        'speichern' => 'gv_sicherung_speichern',
        'zweitschrift' => function () {
            $q = gv_paths();
            return array(array($q['config'], $q['sicherung']), array($q['geheim'], $q['geheim_sicherung']));
        },
        'nachziehen' => 'gv_sicherung_nachziehen',
        'log' => 'gv_log',
        't' => 'gv_t',
        // Die Seite maskiert jede Meldung bei der Ausgabe (gv_e); hier nicht ein zweites Mal.
        'e' => function ($s) { return (string) $s; },
        'home' => $p['home'],
        'ordner' => $p['plugin'],
        'plugin_cfg' => dirname(dirname(__DIR__)) . '/plugin.cfg',
    );
}

/**
 * 0.9.42: Der Teil "cloud_key" einer Sicherung (oben, flach, wie seit 0.9.22). Er geht nicht in die Konfiguration,
 * sondern in geheim.json (gv_sicherung_speichern()). Rueckgabe fuer das Modul: array(Wert|null, Beanstandungen[],
 * Hinweise[]); null heisst "geheim.json bleibt, wie sie ist".
 * Ein leerer Wert ueberschreibt keinen hinterlegten Schluessel und wird genannt (Regel 3). Das erledigt seit dem
 * Umbau auf Modul 1.2.10 das Modul selbst (Regel 20, Stand aus gv_cloud_schluessel_jetzt()): dann wird diese Funktion
 * gar nicht gerufen. Bis dahin bildete sie die Regel hier nach (Frage 5 der Nacht 18.11.2026, Entscheidung des
 * Hausherrn 18.11.2026 "Ich folge deinen Empfehlungen"). Beidseits leer: keine Meldung. Bis 0.9.41 loeschte eine
 * Sicherung mit leerem cloud_key den hinterlegten Schluessel still.
 */
function gv_cloud_schluessel_teil($w)
{
    $m = gv_sicherung_wert_pruefen('cloud_key', $w);
    if ($m) {
        return array(null, $m);
    }
    return array($w, array());
}

/**
 * 0.9.42: Der geltende Stand des Teils "cloud_key" fuer das Modul ('teile_jetzt', Regel 20 des Moduls 1.2.10). Ein
 * Schluessel, der nach trim() leer ist, gilt als leer - wie in der Teilfunktion vor dem Umbau; sonst der Wert, wie er
 * in geheim.json steht (gv_sicherung_speichern() schreibt nur einen Text zurueck).
 */
function gv_cloud_schluessel_jetzt()
{
    $g = gv_geheim();
    $k = isset($g['cloud_key']) ? $g['cloud_key'] : '';
    return (is_scalar($k) && trim((string) $k) !== '') ? $k : '';
}

/** 0.9.42: Der Grund, aus dem der Block tts beim Zurueckspielen abgewiesen wurde (gv_sicherung_vorbehandeln()). */
function gv_sicherung_tts_grund($setzen = null)
{
    static $g = '';
    if ($setzen !== null) {
        $g = (string) $setzen;
    }
    return $g;
}

/**
 * 0.9.42: Der Block tts vor der Pruefung - was bis 0.9.41 gv_ansage_sicherung_vor() an der rohen Datei tat, jetzt nach
 * dem Verwerfen unbekannter Unterschluessel: ein Block mit Sprechtoken oder mit einem unzulaessigen Wert wird
 * unbrauchbar gemacht (gv_sicherung_pruefen() nennt den Grund), sonst vervollstaendigt, und die geltenden Sprechtoken
 * bleiben. Fehlt der Block, behaelt das Modul den geltenden ('fehlt' => 'behalten').
 */
function gv_sicherung_vorbehandeln($bereit)
{
    gv_sicherung_tts_grund('');
    if (!array_key_exists('tts', $bereit)) {
        return $bereit;
    }
    $j = gv_ansage_cfg();
    $jt = isset($j['tts']) && is_array($j['tts']) ? $j['tts'] : array();
    $g = '';
    $pr = is_array($bereit['tts']) ? ansage_wert_pruefen($bereit['tts'], $g, gv_ansage_modi()) : null;
    $tm = ansage_sicherung_mangel($bereit['tts']);
    if ($tm || $pr === null) {
        /* Nur die Namen der Felder, nie ein Wert. */
        gv_sicherung_tts_grund($tm ? sprintf(gv_t('EINST.SICH_TTS_TOKEN'), implode(', ', $tm)) : gv_ansage_grund('tts', $g));
        $bereit['tts'] = 'ABGEWIESEN';
    } else {
        list($tv) = ansage_vervollstaendigen($pr, 'aus');
        $bereit['tts'] = ansage_sicherung_tokens_behalten($tv, $jt);
    }
    return $bereit;
}

/** 0.9.42: Jeder Wert nach denselben Regeln wie bis 0.9.41 (Formular, Sprachansagen). Rueckgabe '' | Text | Liste. */
function gv_sicherung_pruefen($k, $w)
{
    $k = (string) $k;
    if ($k === 'tts' && $w === 'ABGEWIESEN') {
        $g = gv_sicherung_tts_grund();
        return $g !== '' ? $g : gv_ansage_grund('tts', '');
    }
    $aw = gv_ansage_wert($k, $w);
    if ($aw !== null) {
        if ($aw) {
            return '';
        }
        if ($k === 'ansage_regeln') {
            $g = '';
            if (is_array($w)) { ansage_regeln_wert($w, $g); }
            return gv_ansage_grund($k, $g);
        }
        return gv_e(gv_ansage_warum((string) $k, $w));
    }
    return gv_sicherung_wert_pruefen($k, $w);
}

/**
 * 0.9.42: Speichern nach dem Zurueckspielen - wie bis 0.9.41 erst der Cloud-Schluessel, dann die Konfiguration; scheitert
 * die Konfiguration, wird der bisherige Schluessel zurueckgeschrieben ("nichts gespeichert" soll dann stimmen). Beide
 * Dateien ziehen ihre Zweitschrift mit (gv_geheim_speichern(), gv_config_speichern()); geheim.json wird auch dann
 * geschrieben, wenn die Sicherung keinen Schluessel traegt, damit beide Paare danach inhaltsgleich sind.
 */
function gv_sicherung_speichern($neu, $jetzt, $r)
{
    $alt = gv_geheim();
    $g = $alt;
    if (isset($r['teile']['cloud_key']) && is_string($r['teile']['cloud_key'])) {
        $g['cloud_key'] = $r['teile']['cloud_key'];
    }
    if (!gv_geheim_speichern($g)) {
        return false;
    }
    if (!gv_config_speichern($neu, false)) {
        gv_geheim_speichern($alt);
        return false;
    }
    return true;
}

/**
 * 0.9.42: Den Dienst nachziehen und sagen, was mit ihm geschah (Regeln/05). Der Dienst liest die Konfiguration in jeder
 * Runde neu (bin/govee_dienst.php, Hauptschleife) und wird nicht neu gestartet. Abo-Datei und Befehlsbruecke folgen
 * sofort, wie beim Speichern im Reiter MQTT. Bis 0.9.41 geschah nach dem Zurueckspielen nichts davon.
 */
function gv_sicherung_nachziehen($neu)
{
    $h = array(gv_t('EINST.SICH_DIENST'));
    list($ap, $ad) = gv_abo_datei(true);
    if (!$ad) {
        $h[] = sprintf(gv_t('MQTT.M_ABO_DATEI_FEHL'), $ap);
    }
    list($brc, $bwas, $baus) = gv_bruecke_schalten($neu);
    if ($bwas === 'start') {
        $h[] = $brc === 0 ? gv_t('BEFEHL.M_EIN') : sprintf(gv_t('BEFEHL.M_START_FEHL'), $baus);
    } elseif ($bwas === 'stop') {
        $h[] = $brc === 0 ? gv_t('BEFEHL.M_AUS') : sprintf(gv_t('BEFEHL.M_STOP_FEHL'), $baus);
    }
    return $h;
}

/**
 * Die Regeln des Formulars an EINER Stelle (U4). Das Formular im Reiter
 * Einstellungen und das Zurueckspielen einer Sicherung pruefen mit genau
 * diesen Mustern und Grenzen; bis 0.9.22 standen sie nur im Formular.
 */
function gv_regeln()
{
    return array(
        'ip4'       => '/^\d{1,3}(\.\d{1,3}){3}$/',
        'host'      => '/^[A-Za-z0-9][A-Za-z0-9\.\-]{1,80}$/',
        'sku'       => '/^[A-Za-z0-9]{1,16}$/',
        'device'    => '/^[0-9A-Fa-f:]{1,40}$/',
        'topic'     => '#^[A-Za-z0-9_/\-]{1,64}$#',
        'cloud_key' => '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/',
        'zahlen'    => array(
            'intervall'  => array(5, 3600),
            'suchtakt'   => array(0, 1440),
            'wartezeit'  => array(0, 10),
            'cloud_takt' => array(1, 1440),
        ),
        'zeile'     => array('pixel' => array(0, 200), 'kmin' => array(1000, 10000),
                             'kmax' => array(1000, 10000)),
        'zeile_vorgabe' => array('pixel' => 0, 'kmin' => 2700, 'kmax' => 6500),
        'schalter'  => array('mqtt_ein', 'steuerung_ein', 'cloud_ein', 'pt_frei', 'befehle_mqtt_ein', 'loxfarbe_ein'),
    );
}

/**
 * Ist $a als Adresse einer Leuchte zulaessig? (K1, 02.10.2026)
 *
 * Eine Eingabe aus vier Zifferngruppen mit Punkten IST als IPv4-Adresse
 * gemeint. Traegt eine Gruppe mehr als 255, passte sie bis 0.9.24 trotzdem
 * auf das Muster fuer Rechnernamen und wurde gespeichert (192.168.1.300) -
 * die Leuchte war dann nie erreichbar, ohne dass jemand es sagte. Formular
 * und Zurueckspielen pruefen mit dieser einen Funktion.
 * Rueckgabe: '' gueltig, 'bereich' (IPv4-Form, eine Gruppe ueber 255),
 * 'muster' (weder IPv4 noch Rechnername).
 */
function gv_adresse_befund($a)
{
    $a = (string) $a;
    $r = gv_regeln();
    if (preg_match($r['ip4'], $a)) {
        foreach (explode('.', trim($a)) as $gruppe) {
            if ((int) $gruppe > 255) {
                return 'bereich';
            }
        }
        return '';
    }
    return preg_match($r['host'], $a) ? '' : 'muster';
}

/**
 * Welche Formularfelder tragen Zeichen, die das Formular bis 0.9.24 still
 * entfernte (Steuerzeichen, gerade Anfuehrungszeichen)? Rueckgabe:
 * Feld => Sprachschluessel der Spaltenueberschrift. Seit Entscheidung 16
 * (30.09.2026) wird so ein Wert beanstandet statt zurechtgebogen; dieselben
 * Zeichen weist gv_sich_text() beim Zurueckspielen ab.
 */
function gv_zeichen_felder(array $werte)
{
    $titel = array('g_name' => 'EINST.T_NAME', 'g_ip' => 'EINST.T_IP', 'g_sku' => 'EINST.T_SKU',
                   'g_device' => 'EINST.T_DEVICE', 's_name' => 'EINST.T_SZENE_NAME',
                   's_sku' => 'EINST.T_SKU', 's_cmd' => 'EINST.T_SZENE_CMD');
    $aus = array();
    foreach ($werte as $f => $w) {
        if (preg_match('/[\x00-\x1F\x7F"\']/', (string) $w)) {
            $aus[$f] = isset($titel[$f]) ? $titel[$f] : $f;
        }
    }
    return $aus;
}

/** Eine Liste (0, 1, 2 ...) und keine Zuordnung mit Schluesseln? */
function gv_ist_liste($w)
{
    return is_array($w) && ($w === array() || array_keys($w) === range(0, count($w) - 1));
}

/**
 * Text, wie ihn das Formular speichert: das Formular entfernt Steuerzeichen,
 * Anfuehrungszeichen und Leerraum am Rand. In einer eigenen Sicherung steht
 * so etwas deshalb nie; kommt es doch, wird abgewiesen statt entfernt.
 */
function gv_sich_text($w)
{
    return is_string($w) && !preg_match('/[\x00-\x1F\x7F"\']/', $w) && trim($w) === $w;
}

/**
 * Einen Wert aus einer Sicherung pruefen. Rueckgabe: Liste der
 * Beanstandungen, leer = in Ordnung. Ein Schluessel ohne Regel wird
 * abgewiesen - der Schutz faellt geschlossen aus.
 */
function gv_sicherung_wert_pruefen($k, $w)
{
    $r = gv_regeln();
    if (isset($r['zahlen'][$k])) {
        list($u, $o) = $r['zahlen'][$k];
        if (!is_int($w)) {
            return array(sprintf(gv_t('EINST.SICH_W_ZAHL'), $k));
        }
        return ($w < $u || $w > $o) ? array(sprintf(gv_t('EINST.FEHLER_BEREICH'), $k, $u, $o)) : array();
    }
    if (in_array($k, $r['schalter'], true)) {
        return ($w === 0 || $w === 1) ? array() : array(sprintf(gv_t('EINST.SICH_W_SCHALTER'), $k));
    }
    switch ($k) {
        case 'aktionstoken':
            return gv_token_gueltig($w) ? array() : array(gv_t('EINST.SICH_W_TOKEN'));
        case 'cloud_key':
            return (is_string($w) && ($w === '' || preg_match($r['cloud_key'], $w)))
                ? array() : array(gv_t('EINST.SICH_W_KEY'));
        case 'mqtt_topic':
            /* 0.9.47: kein Praefix auf einem gemeinsamen Bereich unter haus/ (Regeln/07) - wie im Formular. */
            if (is_string($w) && hb_bereich($w) !== '') {
                return array('mqtt_topic: ' . sprintf(gv_t('HAUSBEREICH.SICH_W'), hb_bereich($w)));
            }
            return (gv_sich_text($w) && preg_match($r['topic'], $w) && trim($w, '/') === $w)
                ? array() : array('mqtt_topic: ' . gv_t('EINST.FEHLER_TOPIC'));
        case 'nr_hoechste':
            if (!is_int($w)) {
                return array(sprintf(gv_t('EINST.SICH_W_ZAHL'), $k));
            }
            return ($w < 0 || $w > 999) ? array(sprintf(gv_t('EINST.FEHLER_BEREICH'), $k, 0, 999)) : array();
        case 'mitschnitt_bis':
            return (is_int($w) && $w >= 0) ? array() : array(sprintf(gv_t('EINST.SICH_W_ZAHL'), $k));
        case 'schaubild':
            return array_map(function ($x) { return 'schaubild: ' . schaubild_t($x, array('t' => 'gv_t')); }, schaubild_block_pruefen($w));
        case 'geraete':
            return gv_sicherung_geraete_pruefen($w);
        case 'szenen':
            return gv_sicherung_szenen_pruefen($w);
    }
    return array(sprintf(gv_t('EINST.SICH_FREMD'), $k));
}

/**
 * Die Geraeteliste einer Sicherung: eine Liste (keine Zuordnung) von
 * hoechstens acht Zeilen, jede mit denselben Pruefungen wie im Formular.
 * Nichts wird zurechtgebogen (gv_geraete() taete es still).
 */
function gv_sicherung_geraete_pruefen($w)
{
    $r = gv_regeln();
    if (!gv_ist_liste($w) || count($w) > 8) {
        return array(sprintf(gv_t('EINST.SICH_W_LISTE'), 'geraete', 8));
    }
    $m = array();
    $namen = array();
    $nummern = array();
    foreach ($w as $i => $z) {
        $zeile = $i + 1;
        if (!is_array($z) || ($z && gv_ist_liste($z))) {
            $m[] = sprintf(gv_t('EINST.SICH_W_EINTRAG'), 'geraete', $zeile, gv_t('EINST.SICH_W_OBJEKT'));
            continue;
        }
        foreach (array('name', 'art') as $f) {
            if (!array_key_exists($f, $z)) {
                $m[] = sprintf(gv_t('EINST.SICH_W_EINTRAG'), 'geraete', $zeile,
                    sprintf(gv_t('EINST.SICH_W_FELD_FEHLT'), $f));
            }
        }
        foreach (array('name', 'ip', 'sku', 'device') as $f) {
            if (array_key_exists($f, $z) && !gv_sich_text($z[$f])) {
                $m[] = sprintf(gv_t('EINST.SICH_W_EINTRAG'), 'geraete', $zeile,
                    sprintf(gv_t('EINST.SICH_W_TEXT'), $f));
            }
        }
        $art = isset($z['art']) ? $z['art'] : null;
        $ip = (isset($z['ip']) && is_string($z['ip'])) ? $z['ip'] : '';
        $sku = (isset($z['sku']) && is_string($z['sku'])) ? $z['sku'] : '';
        $dev = (isset($z['device']) && is_string($z['device'])) ? $z['device'] : '';
        if ($art !== 'lan' && $art !== 'cloud') {
            $m[] = sprintf(gv_t('EINST.SICH_W_EINTRAG'), 'geraete', $zeile, gv_t('EINST.SICH_W_ART'));
        } elseif ($art === 'lan') {
            if ($ip === '') {
                $m[] = sprintf(gv_t('EINST.FEHLER_IP_FEHLT'), $zeile);
            } elseif (gv_adresse_befund($ip) === 'bereich') {
                $m[] = sprintf(gv_t('EINST.FEHLER_IP_BEREICH'), $zeile, $ip);
            } elseif (gv_adresse_befund($ip) !== '') {
                $m[] = sprintf(gv_t('EINST.FEHLER_IP'), $zeile);
            }
        } else {
            if ($sku === '' || $dev === '') {
                $m[] = sprintf(gv_t('EINST.FEHLER_CLOUD_IDS'), $zeile);
            } elseif (!preg_match($r['sku'], $sku) || !preg_match($r['device'], $dev)) {
                $m[] = sprintf(gv_t('EINST.FEHLER_CLOUD_MUSTER'), $zeile);
            }
        }
        if (array_key_exists('pt', $z) && $z['pt'] !== 0 && $z['pt'] !== 1) {
            $m[] = sprintf(gv_t('EINST.SICH_W_EINTRAG'), 'geraete', $zeile, gv_t('EINST.SICH_W_PT'));
        }
        if (array_key_exists('nr', $z)) {
            if (!is_int($z['nr']) || $z['nr'] < 1 || $z['nr'] > 999 || isset($nummern[$z['nr']])) {
                $m[] = sprintf(gv_t('EINST.SICH_W_EINTRAG'), 'geraete', $zeile, gv_t('EINST.SICH_W_NR'));
            } else {
                $nummern[$z['nr']] = true;
            }
        }
        $zahl_gut = true;
        foreach ($r['zeile'] as $f => $gr) {
            if (!array_key_exists($f, $z)) {
                continue;
            }
            if (!is_int($z[$f]) || $z[$f] < $gr[0] || $z[$f] > $gr[1]) {
                $zahl_gut = false;
                $m[] = sprintf(gv_t('EINST.FEHLER_ZEILENWERT'), $zeile,
                    gv_t('EINST.T_' . strtoupper($f)), $gr[0], $gr[1]);
            }
        }
        $kv = $z + $r['zeile_vorgabe'];
        if ($zahl_gut && $kv['kmin'] >= $kv['kmax']) {
            $m[] = sprintf(gv_t('EINST.FEHLER_KELVIN_REIHE'), $zeile);
        }
        if (isset($z['name']) && is_string($z['name']) && $z['name'] !== '') {
            $klein = strtolower($z['name']);
            if (isset($namen[$klein])) {
                $m[] = sprintf(gv_t('EINST.FEHLER_NAME_DOPPELT'), $zeile, $z['name']);
            }
            $namen[$klein] = true;
        }
    }
    return $m;
}

/**
 * Die eigenen Szenen einer Sicherung: Liste von hoechstens acht Zeilen,
 * Schluessel wie ihn das Formular bildet, Befehle mit gv_pt_pruefen(),
 * kein Titel, den eine eingebaute Szene derselben SKU traegt (U10).
 */
function gv_sicherung_szenen_pruefen($w)
{
    if (!gv_ist_liste($w) || count($w) > 8) {
        return array(sprintf(gv_t('EINST.SICH_W_LISTE'), 'szenen', 8));
    }
    $m = array();
    $belegt = array();
    foreach ($w as $i => $s) {
        $zeile = $i + 1;
        if (!is_array($s) || ($s && gv_ist_liste($s))) {
            $m[] = sprintf(gv_t('EINST.SICH_W_EINTRAG'), 'szenen', $zeile, gv_t('EINST.SICH_W_OBJEKT'));
            continue;
        }
        foreach (array('schluessel', 'name', 'cmd') as $f) {
            if (!array_key_exists($f, $s)) {
                $m[] = sprintf(gv_t('EINST.SICH_W_EINTRAG'), 'szenen', $zeile,
                    sprintf(gv_t('EINST.SICH_W_FELD_FEHLT'), $f));
            }
        }
        foreach (array('name', 'sku') as $f) {
            if (array_key_exists($f, $s) && !gv_sich_text($s[$f])) {
                $m[] = sprintf(gv_t('EINST.SICH_W_EINTRAG'), 'szenen', $zeile,
                    sprintf(gv_t('EINST.SICH_W_TEXT'), $f));
            }
        }
        if (isset($s['name']) && $s['name'] === '') {
            $m[] = sprintf(gv_t('EINST.FEHLER_SZENE_UNVOLLSTAENDIG'), $zeile);
        }
        if (array_key_exists('schluessel', $s)) {
            if (!is_string($s['schluessel']) || !preg_match('/^[a-z0-9_]{1,33}$/', $s['schluessel'])) {
                $m[] = sprintf(gv_t('EINST.FEHLER_SZENE_NAME'), $zeile);
            } elseif (isset($belegt[$s['schluessel']])) {
                $m[] = sprintf(gv_t('EINST.FEHLER_SZENE_DOPPELT'), $zeile, $s['schluessel']);
            } else {
                $belegt[$s['schluessel']] = true;
            }
        }
        if (array_key_exists('cmd', $s)) {
            $cmd = $s['cmd'];
            $nur_text = gv_ist_liste($cmd);
            foreach ($nur_text ? $cmd : array() as $c) {
                if (!is_string($c)) {
                    $nur_text = false;
                }
            }
            if (!$nur_text || !$cmd) {
                $m[] = sprintf(gv_t('EINST.FEHLER_SZENE_CMD'), $zeile, gv_t('EINST.SICH_W_CMD'));
            } else {
                list($geprueft, $meldung) = gv_pt_pruefen($cmd);
                if ($geprueft === null) {
                    $m[] = sprintf(gv_t('EINST.FEHLER_SZENE_CMD'), $zeile, $meldung);
                }
            }
        }
        if (isset($s['name']) && is_string($s['name'])
            && gv_szene_titel_belegt($s['name'], (isset($s['sku']) && is_string($s['sku'])) ? $s['sku'] : '')) {
            $m[] = sprintf(gv_t('EINST.FEHLER_SZENE_TITEL'), $zeile, $s['name'],
                (isset($s['sku']) && is_string($s['sku'])) ? $s['sku'] : '');
        }
    }
    return $m;
}

/**
 * Traegt eine eigene Szene denselben Titel wie eine eingebaute derselben
 * SKU? (U10) Der Titel in der Importdatei lautet "<Geraet> - <Szenenname>
 * (<SKU>)"; gleich ist er, wenn Name und SKU gleich sind. Verglichen wird
 * ohne Gross-/Kleinschreibung (nur ASCII, wie beim Namensvergleich der
 * Geraete) mit dem Klartext der eingestellten Sprache - die andere Sprache
 * wird nicht verglichen.
 */
function gv_szene_titel_belegt($name, $sku)
{
    $n = strtolower(trim((string) $name));
    $s = strtolower(trim((string) $sku));
    foreach (gv_szenen() as $sz) {
        if (strtolower($sz['sku']) === $s && strtolower(gv_klartext($sz['name'])) === $n) {
            return true;
        }
    }
    return false;
}

/**
 * 0.9.42: Die Sicherung als Feld - Kopf (_hinweis, _plugin, _fassung, _stand, bei Bedarf _warnung) und Inhalt baut das
 * gemeinsame Sicherungsmodul (sicherung_bauen()) aus der Konfiguration und dem Cloud-Schluessel. Sprechtoken und
 * Vermerke laesst die Beschreibung weg. X-3 wie bisher: wuerde das Zurueckspielen genau diese Datei abweisen, sagt es
 * der Kopf _warnung, nur mit Namen, nie mit Werten; geliefert wird sie trotzdem.
 */
function gv_sicherung_daten()
{
    $g = gv_geheim();
    return sicherung_bauen(gv_sicherung_beschreibung(), gv_config(), array('cloud_key' => (string) $g['cloud_key']));
}

/** Die Sicherungsdatei als JSON-Text, oder false, wenn er sich nicht bilden laesst. */
function gv_sicherung_datei()
{
    $js = sicherung_json(gv_sicherung_daten());
    return $js === '' ? false : $js;
}

/**
 * X-3: Wuerde die EIGENE Sicherung beim Zurueckspielen bestehen? Seit 0.9.42 dieselbe Pruefung des Moduls wie beim
 * Zurueckspielen (sicherung_selbstpruefung()), ohne etwas zu schreiben. Rueckgabe: die Namen der Schluessel, die
 * abgewiesen wuerden (nie Werte); leer, wenn die Sicherung durchginge.
 */
function gv_rueckspiel_befund()
{
    $cfg = gv_config();
    return sicherung_selbstpruefung(gv_sicherung_beschreibung(), gv_sicherung_daten(), $cfg);
}

/**
 * Einmalmeldung nach dem POST (U5, Regeln/04): eine Datei im Datenordner,
 * 0600, beim folgenden GET gelesen UND geloescht; aelter als 120 s wird
 * verworfen. Aktionstoken und Cloud-Schluessel werden vor dem Schreiben
 * unkenntlich gemacht. Bauform ak_einmal_*() aus AnkerSolix 0.9.21.
 */
function gv_einmal_schreiben($meldungen, $fehler, $test, $hinweise = array(), $eingaben = null)
{
    $p = gv_paths();
    $geheim = array();
    $cfg = gv_config(false);
    $g = gv_geheim();
    foreach (array(isset($cfg['aktionstoken']) ? $cfg['aktionstoken'] : '',
                   isset($g['cloud_key']) ? $g['cloud_key'] : '') as $w) {
        if (is_string($w) && strlen($w) >= 4) {
            $geheim[] = $w;
            $geheim[] = gv_e($w);
        }
    }
    $weg = function ($t) use ($geheim) {
        return $geheim ? str_replace($geheim, '***', (string) $t) : (string) $t;
    };
    return gv_json_schreiben($p['datadir'] . '/einmalmeldung.json', array(
        'zeit'      => time(),
        'meldungen' => array_map($weg, array_values((array) $meldungen)),
        'fehler'    => array_map($weg, array_values((array) $fehler)),
        'test'      => $weg($test),
        // b1: Hinweise, die das Speichern nicht verhinderten
        'hinweise'  => array_map($weg, array_values((array) $hinweise)),
        // X-2: nur nach einer Beanstandung gesetzt, Geheimnisse nie darin
        // (gv_eingaben_sammeln()).
        'eingaben'  => is_array($eingaben) ? $eingaben : null,
    ), 0600);
}

function gv_einmal_lesen()
{
    $f = gv_paths()['datadir'] . '/einmalmeldung.json';
    if (!is_file($f)) {
        return null;
    }
    $d = json_decode((string) @file_get_contents($f), true);
    @unlink($f);
    if (!is_array($d) || !isset($d['zeit']) || abs(time() - (int) $d['zeit']) > 120) {
        return null;
    }
    $liste = function ($x) {
        return is_array($x) ? array_values(array_map('strval', array_filter($x, 'is_scalar'))) : array();
    };
    return array(
        'meldungen' => $liste(isset($d['meldungen']) ? $d['meldungen'] : null),
        'fehler'    => $liste(isset($d['fehler']) ? $d['fehler'] : null),
        'test'      => isset($d['test']) && is_scalar($d['test']) ? (string) $d['test'] : '',
        'hinweise'  => $liste(isset($d['hinweise']) ? $d['hinweise'] : null),
        'eingaben'  => isset($d['eingaben']) && is_array($d['eingaben']) ? $d['eingaben'] : null,
    );
}

/* ---------------- Eingaben nach einer Beanstandung (X-2) ----------------
 *
 * Regeln/04 "Nach einer Beanstandung stehen die eingetippten Werte wieder im
 * Formular" (Hausregel seit 30.09.2026). Seit der Umleitung nach jedem POST
 * (U5) zeigte der GET danach die gespeicherten Werte: wer acht Zeilen richtig
 * und eine falsch eintrug, tippte alles neu - und seit Entscheidung 16 wird
 * bei einer Beanstandung gar nichts gespeichert.
 *
 * Nur nach einer Beanstandung, nur das eine Formular, nur seine Felder. Nie
 * Geheimnisse: der Cloud-Schluessel steht in keiner Liste, und ein Wert, der
 * das Aktionstoken oder den gespeicherten Cloud-Schluessel enthaelt, reist
 * nicht (das Feld zeigt dann den gespeicherten Stand). Bauform wie
 * zd_eingabe*() aus Zendure (Verbesserungsbau 01.10.2026). */

/** Zeilen der beiden Tabellen im Formular Einstellungen (Geraete, eigene Szenen). */
define('GV_FORM_ZEILEN', 8);

/** Die Felder je Formular: text (ein Wert), liste (je Tabellenzeile), haken. */
function gv_eingabe_felder($form)
{
    if ($form === 'settings') {
        return array(
            'text'  => array_keys(gv_regeln()['zahlen']),
            /* g_nr (verstecktes Feld) reist bewusst NICHT: die Nummer kommt
             * aus der gespeicherten Zeile derselben Stelle. Reiste eine
             * beanstandete Nummer mit, stuende sie beim naechsten Absenden
             * wieder da (Entscheidung 19, FEHLER_NR). */
            'liste' => array('g_name', 'g_art', 'g_ip', 'g_sku', 'g_device', 'g_pixel',
                             'g_kmin', 'g_kmax', 'g_pt', 's_name', 's_sku', 's_cmd'),
            'haken' => array('steuerung_ein', 'pt_frei', 'cloud_ein', 'loxfarbe_ein'),
        );
    }
    if ($form === 'mqtt') {
        return array('text' => array('mqtt_topic'), 'liste' => array(), 'haken' => array('mqtt_ein', 'befehle_mqtt_ein'));
    }
    return null;
}

/**
 * Die eingetippten Werte eines Formulars aus $_POST, fuer die Einmalmeldung.
 * Ein Wert, der kein gueltiges UTF-8 ist, laenger als 512 Byte oder ein
 * Geheimnis enthaelt, reist nicht mit (sonst scheiterte json_encode und mit
 * ihm die Umleitung) - das Feld zeigt dann den gespeicherten Stand.
 */
function gv_eingaben_sammeln($form, array $beanstandet)
{
    $f = gv_eingabe_felder($form);
    if ($f === null || !$beanstandet) {
        return null;
    }
    $cfg = gv_config(false);
    $g = gv_geheim();
    $geheim = array();
    foreach (array(isset($cfg['aktionstoken']) ? $cfg['aktionstoken'] : '',
                   isset($g['cloud_key']) ? $g['cloud_key'] : '') as $w) {
        if (is_string($w) && strlen($w) >= 4) {
            $geheim[] = $w;
        }
    }
    $ok = function ($v) use ($geheim) {
        if (!is_string($v) || strlen($v) > 512 || preg_match('//u', $v) !== 1) {
            return false;
        }
        foreach ($geheim as $s) {
            if (strpos($v, $s) !== false) {
                return false;
            }
        }
        return true;
    };
    $werte = array();
    foreach ($f['text'] as $k) {
        if (isset($_POST[$k]) && $ok($_POST[$k])) {
            $werte[$k] = $_POST[$k];
        }
    }
    foreach ($f['liste'] as $k) {
        if (isset($_POST[$k]) && is_array($_POST[$k])) {
            $l = array();
            for ($i = 0; $i < GV_FORM_ZEILEN; $i++) {
                $l[] = (isset($_POST[$k][$i]) && $ok($_POST[$k][$i])) ? $_POST[$k][$i] : null;
            }
            $werte[$k] = $l;
        }
    }
    foreach ($f['haken'] as $k) {
        $werte[$k] = isset($_POST[$k]) ? '1' : '';
    }
    return array('form' => $form, 'werte' => $werte,
                 'beanstandet' => array_values(array_unique(array_map('strval', $beanstandet))));
}

/** Die Eingaben aus der Einmalmeldung annehmen (nur bekannte Felder, nur Text); ohne Argument: der Stand. */
function gv_eingaben_setzen($roh = null)
{
    static $ein = array('form' => '', 'werte' => array(), 'beanstandet' => array());
    if ($roh === null) {
        return $ein;
    }
    if (!is_array($roh) || !isset($roh['form']) || !is_string($roh['form'])) {
        return $ein;
    }
    $f = gv_eingabe_felder($roh['form']);
    if ($f === null) {
        return $ein;
    }
    $w = isset($roh['werte']) && is_array($roh['werte']) ? $roh['werte'] : array();
    $werte = array();
    foreach (array_merge($f['text'], $f['haken']) as $k) {
        if (isset($w[$k]) && is_string($w[$k])) {
            $werte[$k] = $w[$k];
        }
    }
    foreach ($f['liste'] as $k) {
        if (isset($w[$k]) && is_array($w[$k])) {
            $l = array();
            for ($i = 0; $i < GV_FORM_ZEILEN; $i++) {
                $l[$i] = (isset($w[$k][$i]) && is_string($w[$k][$i])) ? $w[$k][$i] : null;
            }
            $werte[$k] = $l;
        }
    }
    $bean = array();
    if (isset($roh['beanstandet']) && is_array($roh['beanstandet'])) {
        foreach ($roh['beanstandet'] as $b) {
            if (is_string($b) && preg_match('/^[a-z_]{1,20}(#[0-7])?\z/', $b)) {
                $bean[] = $b;
            }
        }
    }
    if ($bean) {
        $ein = array('form' => $roh['form'], 'werte' => $werte, 'beanstandet' => $bean);
    }
    return $ein;
}

/** Wert eines Felds der Tabellen (Zeile $i), nur im Formular Einstellungen. */
function gv_eingabe_zeile($feld, $i, $gespeichert)
{
    $ein = gv_eingaben_setzen();
    if ($ein['form'] === 'settings' && isset($ein['werte'][$feld]) && is_array($ein['werte'][$feld])
        && isset($ein['werte'][$feld][$i]) && is_string($ein['werte'][$feld][$i])) {
        return $ein['werte'][$feld][$i];
    }
    return $gespeichert;
}

/** Die gespeicherten Werte eines Formulars mit den Eingaben ueberlagern (nur Schluessel der Konfiguration). */
function gv_eingaben_ueberlagern(array $cfg, $form)
{
    $ein = gv_eingaben_setzen();
    if ($ein['form'] !== $form) {
        return $cfg;
    }
    $f = gv_eingabe_felder($form);
    foreach (array_merge($f['text'], $f['haken']) as $k) {
        if (array_key_exists($k, $cfg) && isset($ein['werte'][$k]) && is_string($ein['werte'][$k])) {
            $cfg[$k] = $ein['werte'][$k];
        }
    }
    return $cfg;
}

/** Das Merkmal am beanstandeten Feld: rot umrandet und fuer Vorleseprogramme markiert. */
function gv_markierung($feld)
{
    $ein = gv_eingaben_setzen();
    return in_array((string) $feld, $ein['beanstandet'], true)
        ? ' class="sm-beanstandet" aria-invalid="true"' : '';
}

/**
 * Eine Adresse ohne curl abrufen und den Statuscode lesen (C10). Statt der
 * vordefinierten Variablen der HTTP-Kopfzeilen, die PHP 8.5 als veraltet fuehrt, kommen
 * die Kopfzeilen aus stream_get_meta_data(). Bauform eb_http_abruf() aus
 * Einspeisebremse 0.9.28. Rueckgabe: array(Rumpf|false, Statuscode).
 */
function gv_http_abruf($url, $ctx)
{
    $fp = @fopen($url, 'r', false, $ctx);
    if ($fp === false) {
        return array(false, 0);
    }
    $meta = @stream_get_meta_data($fp);
    $t = @stream_get_contents($fp);
    @fclose($fp);
    $code = 0;
    $kopf = (is_array($meta) && isset($meta['wrapper_data']) && is_array($meta['wrapper_data']))
        ? $meta['wrapper_data'] : array();
    foreach ($kopf as $z) {
        if (is_string($z) && preg_match('#^HTTP/\S+\s+([0-9]{3})#', $z, $m)) {
            $code = (int) $m[1];
        }
    }
    return array($t, $code);
}

/**
 * 0.9.47 (Entscheidung des Hausherrn 23.11.2026 "Nur gemeinsame Bereiche", Regeln/07): Zeile im Reiter Test -
 * faellt das gespeicherte Themen-Praefix auf einen gemeinsamen Bereich unter haus/? Speichern und Zurueckspielen
 * weisen ein solches Praefix ab; ein schon gespeichertes bleibt in Betrieb und ist hier rot, grau bei ausgeschaltetem MQTT.
 * Liste und Pruefung aus dem gemeinsamen Modul haus_bereiche.php. Rueckgabe array(stand, html).
 */
function gv_pruef_praefix_haus($cfg)
{
    $p = (trim((string) $cfg['mqtt_topic'], '/') !== '' ? trim((string) $cfg['mqtt_topic'], '/') : 'govee');
    $b = hb_bereich($p);
    if ($b !== '') {
        if (!(!empty($cfg['mqtt_ein']))) {
            return array(-1, sprintf(gv_t('HAUSBEREICH.A_AUS'), gv_e($p), gv_e($b)));
        }
        return array(0, sprintf(gv_t('HAUSBEREICH.A_NEIN'), gv_e($p), gv_e($b)));
    }
    return array(1, sprintf(gv_t('HAUSBEREICH.A_JA'), gv_e($p)));
}

/**
 * 0.9.47: einmal je Aenderung eine Protokollzeile, solange das Praefix auf einen gemeinsamen Bereich faellt; der
 * Versand bleibt, wie er ist. Gemerkt in praefix_haus_gemeldet.txt im Datenordner. Rueckgabe der Bereich oder ''.
 */
function gv_praefix_haus_melden($cfg, $merk = null)
{
    $p = (trim((string) $cfg['mqtt_topic'], '/') !== '' ? trim((string) $cfg['mqtt_topic'], '/') : 'govee');
    if ($merk === null) {
        $merk = gv_paths()['datadir'] . '/praefix_haus_gemeldet.txt';
    }
    $b = hb_melden_faellig($p, $merk);
    if ($b !== '') {
        gv_log(hb_logtext($p, $b));
    }
    return $b;
}

if (!function_exists('gv_meld_block')) {

/* ---------------- Statusmeldungen an SignalBot (0.9.47, gemeinsames Modul meldung.php) ----------------
 *
 * Auftrag des Hausherrn 23.11.2026, Entscheidungen 23.11.2026 ("haus/meldung (Empfehlung)", "Wie empfohlen"): dieselben
 * Anlaesse wie die Ansage, eigener Haken je Anlass, ab Werk aus; Sperre, Bremse und Versand im Modul. Die Erkennung legt
 * einen Anlass hin, wenn Ansage ODER Meldung ihn will (gv_ansage_anlass_an()); der Sender trennt die Wege wieder.
 */

/** Die ab-Werk-Haken der Ansage dieser Linie: so stehen auch die Haken der Meldung, solange der Block nie gespeichert ist. */
function gv_meld_haken_vorgabe()
{
    return array('geraet' => 0, 'konto' => 1);
}

/** Der wirksame Block 'meldung' fuer den Betrieb (ungueltig gespeichert gilt als aus und wird im Formular genannt). */
function gv_meld_block($cfg = null)
{
    if ($cfg === null) { $cfg = gv_ansage_cfg(); }
    list($b) = meld_block(array_key_exists('meldung', $cfg) ? $cfg['meldung'] : null, gv_ansage_anlaesse(), gv_meld_haken_vorgabe());
    return $b;
}

/** Die Beanstandungen eines gespeicherten Blocks (leer = gueltig). */
function gv_meld_bean($cfg = null)
{
    if ($cfg === null) { $cfg = gv_ansage_cfg(); }
    list(, $f) = meld_block(array_key_exists('meldung', $cfg) ? $cfg['meldung'] : null, gv_ansage_anlaesse(), gv_meld_haken_vorgabe());
    return $f;
}

/** Der Kontext des Moduls: Datenordner (data/plugins/<ordner>, daraus der Absender) und Texte - wie bei der Ansage. */
function gv_meld_k()
{
    return gv_ansage_k();
}

/** Fuer die Ansage nur Eintraege, deren Ansage-Haken gesetzt ist; ein Eintrag ohne bekannten Anlass bleibt wie bisher. */
function gv_meld_nur_ansage(array $l, $cfg = null)
{
    if ($cfg === null) { $cfg = gv_ansage_cfg(); }
    $anl = gv_ansage_anlaesse();
    $aus = array();
    foreach ($l as $e) {
        if (is_array($e) && array_key_exists(meld_anlass_von($e), $anl) && !gv_ansage_anlass_sprache(meld_anlass_von($e), $cfg)) { continue; }
        $aus[] = $e;
    }
    return $aus;
}

/** Die Eintraege an SignalBot melden. Protokoll: eine Zeile, wenn gesendet oder gescheitert (nie der Text). */
function gv_meld_senden(array $l, $cfg = null)
{
    if ($cfg === null) { $cfg = gv_ansage_cfg(); }
    $b = gv_meld_block($cfg);
    if (empty($b['ein']) || !$l) { return null; }
    $a = meld_regel_senden($l, $b, gv_meld_k());
    if ($a['regel'] === '' || in_array($a['regel'], array('BREMSE', 'STAND', 'ORDNER'), true)) {
        gv_log(meld_regel_kurz($a));
    }
    return $a;
}

/** Der Knopf "Testmeldung senden": array(angenommen, Satz). Geht an Haken, Sperre und Bremse vorbei. */
function gv_meld_test()
{
    $r = meld_testmeldung(gv_meld_k());
    gv_log('Testmeldung an SignalBot: ' . ($r[0] ? 'angenommen' : 'nicht angenommen'));
    return $r;
}
}
