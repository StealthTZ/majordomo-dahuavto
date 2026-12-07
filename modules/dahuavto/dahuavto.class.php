<?php
/**
 * Dahua Intercom (VTO) for MajorDoMo
 *
 * Stage 1: event stream listener, call state, TTS, visitor snapshot.
 *
 * @package MajorDoMo
 * @version 0.4.0
 */
class dahuavto extends module
{
    const VERSION = '0.4.0';
    const CLASS_NAME = 'DahuaIntercom';
    const OBJECT_NAME = 'DahuaVTO';
    const CYCLE_VAR = 'cycle_dahuavtoRun';
    const SNAP_DIR = 'cms/cached/dahuavto/';
    const EVENTS_LIMIT = 100;
    const RING_TIMEOUT = 120; // s, fallback if the panel sends no end event
    const TALK_TIMEOUT = 600; // s, same for an answered call
    const HANGUP_GRACE = 3;   // s, wait for "answered" after a hangup signal
    const SAY_GAP = 3;        // s, guard against a burst of ring starts
    const LOST_LOG_DELAY = 60; // s, offline time before a journal record

    // cycle runtime state, memory only
    public $buf = '';
    public $props = array();
    public $call = array('status' => 'idle');
    public $streamOk = 0;
    public $streamCode = 0;
    public $streamSince = 0;
    public $abortReason = '';
    public $lastTick = 0;
    public $lastRun = 0;
    public $lastSay = 0;
    public $cfgSig = '';
    public $cfgChanged = 0;
    public $linkLostAt = 0;
    public $linkLostLogged = 0;
    public $lastRingAt = 0;
    public $cycleStarted = 0;
    public $connects = 0;
    public $lastData = 0;
    public $lastParsed = 0;
    public $boundary = '--myboundary';
    public $photoJobs = array();
    public $callEvent = 0;
    public $lastDiag = 0;
    public $recent = array();
    public $lastVoiceOpen = 0;
    public $flagSeen = null;
    public $flagResetAt = 0;
    public $flagResetTries = 0;


    function __construct()
    {
        $this->name = "dahuavto";
        $this->title = "Dahua Intercom";
        $this->module_category = "<#LANG_SECTION_DEVICES#>";
        $this->checkInstalled();
    }

    function saveParams($data = 1)
    {
        $p = array();
        return parent::saveParams($p);
    }

    function getParams()
    {
    }

    function run()
    {
        if ($this->action != 'admin') {
            // no public frontend at this stage
            $this->result = '';
            return;
        }
        $out = array();
        $this->admin($out);
        $this->data = $out;
        $p = new parser(DIR_TEMPLATES . $this->name . "/" . $this->name . ".html", $this->data, $this);
        $this->result = $p->result;
    }

    // ---------------------------------------------------------------
    // Config
    // ---------------------------------------------------------------

    function defaults()
    {
        return array(
            'ENABLED' => 1,
            'HOST' => '',
            'USER' => 'admin',
            'PASS' => '',
            'SAY_RING' => 'Звонок в дверь',
            'SAY_DOOR' => '',
            'SAY_MISSED' => '',
            'SAY_LEVEL' => 2,
            'SAY_REPEAT' => 5,
            'SAY_DENY' => 'Сейчас никто не звонит',
            'LOCK1_NAME' => 'Калитка',
            'LOCK2_NAME' => '',
            'HANGUP_ON_OPEN' => 1,
            'VOICE_DEVICE' => '',
            'VOICE_LOCK' => 1,
            'VOICE_WINDOW' => 60,
            'TG_RING' => 0,
            'TG_MISSED' => 0,
            'TG_DOOR' => 0,
            'TG_TO' => 'all',
            'QUIET_FROM' => '',
            'QUIET_TO' => '',
            'SNAP_KEEP' => 50,
            'DEBUG' => 0
        );
    }

    function loadConfig()
    {
        $prev = is_array($this->config) ? $this->config : array();
        $cfg = $this->getConfig();
        if (!is_array($cfg) || !$cfg) {
            // empty answer: first run or a DB hiccup; never drop a working config
            $cfg = !empty($prev['HOST']) ? $prev : array();
        }
        $this->config = array_merge($this->defaults(), $cfg);
        return $this->config;
    }

    function configSig()
    {
        return md5(serialize($this->config));
    }

    function isConfigured()
    {
        return ($this->config['ENABLED'] && $this->config['HOST'] != '' && $this->config['USER'] != '' && $this->config['PASS'] != '');
    }

    function rootDir()
    {
        return dirname(dirname(dirname(__FILE__))) . '/';
    }

    function webRoot()
    {
        return defined('ROOTHTML') ? ROOTHTML : '/';
    }

    // ---------------------------------------------------------------
    // Admin panel
    // ---------------------------------------------------------------

    function admin(&$out)
    {
        $this->loadConfig();

        $op = gr('dv_op');
        if ($op != '') {
            $this->ajax($op);
        }

        $form = $this->config;
        $errors = array();
        $tab = (gr('dv_tab') == 'settings') ? 'settings' : 'overview';

        if (gr('dv_save') != '') {
            $form = $this->readForm();
            $errors = $this->validateForm($form);
            if (!$errors) {
                $this->config = $form;
                $this->saveConfig();
                $this->redirect("?dv_tab=settings&dv_saved=1");
            }
            $tab = 'settings';
        }

        $out['TAB'] = $tab;
        $out['SAVED'] = (gr('dv_saved') != '' && !$errors) ? 'Настройки сохранены. Сервис применит их в течение 10 секунд.' : '';
        $out['FORM_ERROR'] = $errors ? 'Настройки не сохранены. Исправьте отмеченные поля.' : '';

        $out['F_ENABLED'] = $form['ENABLED'] ? ' checked' : '';
        $out['F_DEBUG'] = $form['DEBUG'] ? ' checked' : '';
        $out['F_HOST'] = $this->esc($form['HOST']);
        $out['F_USER'] = $this->esc($form['USER']);
        $out['F_PASS_HINT'] = ($this->config['PASS'] != '') ? 'Сохранён. Оставьте пустым, чтобы не менять' : 'Пароль учётной записи панели';
        $out['F_SAY_RING'] = $this->esc($form['SAY_RING']);
        $out['F_SAY_DOOR'] = $this->esc($form['SAY_DOOR']);
        $out['F_SAY_MISSED'] = $this->esc($form['SAY_MISSED']);
        $out['F_SAY_LEVEL'] = (int)$form['SAY_LEVEL'];
        $out['F_SAY_REPEAT'] = (int)$form['SAY_REPEAT'];
        $out['F_QUIET_FROM'] = $this->esc($form['QUIET_FROM']);
        $out['F_QUIET_TO'] = $this->esc($form['QUIET_TO']);
        $out['F_SNAP_KEEP'] = (int)$form['SNAP_KEEP'];

        foreach (array('HOST', 'USER', 'PASS', 'SAY', 'SAY_LEVEL', 'SAY_REPEAT', 'QUIET', 'SNAP_KEEP') as $k) {
            $out['E_' . $k] = isset($errors[$k]) ? $this->esc($errors[$k]) : '';
        }

        $out['F_SAY_DENY'] = $this->esc($form['SAY_DENY']);
        $out['F_LOCK1_NAME'] = $this->esc($form['LOCK1_NAME']);
        $out['F_LOCK2_NAME'] = $this->esc($form['LOCK2_NAME']);
        $out['F_VOICE_WINDOW'] = (int)$form['VOICE_WINDOW'];
        $out['F_HANGUP_ON_OPEN'] = !empty($form['HANGUP_ON_OPEN']) ? ' checked' : '';
        $out['F_VOICE_LOCK1'] = ((int)$form['VOICE_LOCK'] != 2) ? ' selected' : '';
        $out['F_VOICE_LOCK2'] = ((int)$form['VOICE_LOCK'] == 2) ? ' selected' : '';
        foreach (array('LOCK', 'VOICE_DEVICE', 'VOICE_LOCK', 'VOICE_WINDOW') as $k) {
            $out['E_' . $k] = isset($errors[$k]) ? $this->esc($errors[$k]) : '';
        }
        $opts = '<option value="">Не использовать</option>';
        $found = ($form['VOICE_DEVICE'] == '');
        $devices = $this->flagDevices();
        foreach ($devices as $d) {
            $sel = '';
            if ($d['LINKED_OBJECT'] == $form['VOICE_DEVICE']) {
                $sel = ' selected';
                $found = true;
            }
            $opts .= '<option value="' . $this->esc($d['LINKED_OBJECT']) . '"' . $sel . '>' . $this->esc($d['TITLE'] . ' (' . $d['LINKED_OBJECT'] . ')') . '</option>';
        }
        if (!$found) {
            $opts .= '<option value="' . $this->esc($form['VOICE_DEVICE']) . '" selected>Устройство не найдено</option>';
        }
        $out['VOICE_OPTIONS'] = $opts;
        $out['VOICE_NOTE'] = $devices ? '' : 'В «Простых устройствах» нет ни одного реле. Создайте устройство типа «Реле», например «Флаг калитки», и оно появится в списке.';

        foreach (array('TG_RING', 'TG_MISSED', 'TG_DOOR') as $k) {
            $out['F_' . $k] = !empty($form[$k]) ? ' checked' : '';
        }
        $tgOpts = '';
        foreach ($this->tgRecipients() as $val => $title) {
            $tgOpts .= '<option value="' . $this->esc($val) . '"' . ((string)$val === (string)$form['TG_TO'] ? ' selected' : '') . '>' . $this->esc($title) . '</option>';
        }
        $out['TG_OPTIONS'] = $tgOpts;
        $out['TG_NOTE'] = $this->tgAvailable() ? '' : 'Модуль telegram не найден. Установите и настройте его, тогда уведомления заработают.';
        $out['E_TG'] = isset($errors['TG']) ? $this->esc($errors['TG']) : '';

        $out['VERSION'] = self::VERSION;
        $out['OBJECT_NAME'] = self::OBJECT_NAME;
    }

    function esc($s)
    {
        return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    }

    function readForm()
    {
        $f = $this->config;
        $f['ENABLED'] = gr('enabled') != '' ? 1 : 0;
        $f['DEBUG'] = gr('debug') != '' ? 1 : 0;
        $f['HOST'] = preg_replace('~^https?://~i', '', gr('host'));
        $f['HOST'] = rtrim($f['HOST'], '/');
        $f['USER'] = gr('user');
        $pass = gr('pass', 'raw');
        if (is_string($pass) && $pass !== '') {
            $f['PASS'] = $pass;
        }
        $f['SAY_RING'] = gr('say_ring');
        $f['SAY_DOOR'] = gr('say_door');
        $f['SAY_MISSED'] = gr('say_missed');
        $f['SAY_LEVEL'] = gr('say_level');
        $f['SAY_REPEAT'] = gr('say_repeat');
        $f['QUIET_FROM'] = gr('quiet_from');
        $f['QUIET_TO'] = gr('quiet_to');
        $f['SNAP_KEEP'] = gr('snap_keep');
        $f['SAY_DENY'] = gr('say_deny');
        $f['LOCK1_NAME'] = gr('lock1_name');
        $f['LOCK2_NAME'] = gr('lock2_name');
        $f['HANGUP_ON_OPEN'] = gr('hangup_on_open') != '' ? 1 : 0;
        $f['VOICE_DEVICE'] = gr('voice_device');
        $f['VOICE_LOCK'] = gr('voice_lock');
        $f['VOICE_WINDOW'] = gr('voice_window');
        $f['TG_RING'] = gr('tg_ring') != '' ? 1 : 0;
        $f['TG_MISSED'] = gr('tg_missed') != '' ? 1 : 0;
        $f['TG_DOOR'] = gr('tg_door') != '' ? 1 : 0;
        $f['TG_TO'] = gr('tg_to');
        return $f;
    }

    function validateForm(&$f)
    {
        $e = array();
        if ($f['HOST'] == '') {
            if ($f['ENABLED']) {
                $e['HOST'] = 'Укажите IP-адрес панели, например 192.168.0.200.';
            }
        } elseif (!preg_match('/^[a-z0-9]([a-z0-9\.\-]*[a-z0-9])?(:\d{1,5})?$/i', $f['HOST'])) {
            $e['HOST'] = 'Адрес записан неверно. Нужен IP или имя хоста без пробелов.';
        }
        if ($f['USER'] == '') {
            $e['USER'] = 'Укажите логин учётной записи панели.';
        }
        if ($f['PASS'] == '' && $f['ENABLED']) {
            $e['PASS'] = 'Укажите пароль учётной записи панели.';
        }
        foreach (array('SAY_RING', 'SAY_DOOR', 'SAY_MISSED', 'SAY_DENY') as $k) {
            if (strlen($f[$k]) > 400) {
                $e['SAY'] = 'Фраза слишком длинная. Сократите её до 200 знаков.';
            }
        }
        if (!preg_match('/^\d$/', (string)$f['SAY_LEVEL'])) {
            $e['SAY_LEVEL'] = 'Уровень важности: число от 0 до 9.';
        } else {
            $f['SAY_LEVEL'] = (int)$f['SAY_LEVEL'];
        }
        if (!preg_match('/^\d{1,2}$/', (string)$f['SAY_REPEAT']) || ((int)$f['SAY_REPEAT'] != 0 && ((int)$f['SAY_REPEAT'] < 3 || (int)$f['SAY_REPEAT'] > 60))) {
            $e['SAY_REPEAT'] = 'Интервал повтора: 0 (без повтора) или от 3 до 60 секунд.';
        } else {
            $f['SAY_REPEAT'] = (int)$f['SAY_REPEAT'];
        }
        $re = '/^([01]\d|2[0-3]):[0-5]\d$/';
        if ($f['QUIET_FROM'] != '' || $f['QUIET_TO'] != '') {
            if (!preg_match($re, $f['QUIET_FROM']) || !preg_match($re, $f['QUIET_TO'])) {
                $e['QUIET'] = 'Заполните оба времени в формате ЧЧ:ММ или очистите оба поля.';
            } elseif ($f['QUIET_FROM'] == $f['QUIET_TO']) {
                $e['QUIET'] = 'Начало и конец тихих часов совпадают.';
            }
        }
        if ($f['LOCK1_NAME'] == '') {
            $e['LOCK'] = 'Дайте замку название, например «Калитка».';
        } elseif (strlen($f['LOCK1_NAME']) > 80 || strlen($f['LOCK2_NAME']) > 80) {
            $e['LOCK'] = 'Название замка слишком длинное.';
        }
        if ($f['VOICE_DEVICE'] != '') {
            $known = false;
            foreach ($this->flagDevices() as $d) {
                if ($d['LINKED_OBJECT'] == $f['VOICE_DEVICE']) {
                    $known = true;
                }
            }
            if (!$known) {
                $e['VOICE_DEVICE'] = 'Такого устройства нет в «Простых устройствах». Выберите другое.';
            }
        }
        $f['VOICE_LOCK'] = ((string)$f['VOICE_LOCK'] === '2') ? 2 : 1;
        if ($f['VOICE_LOCK'] == 2 && $f['LOCK2_NAME'] == '') {
            $e['VOICE_LOCK'] = 'Второй замок не задан. Дайте ему название или выберите первый.';
        }
        if (!preg_match('/^\d{1,3}$/', (string)$f['VOICE_WINDOW']) || (int)$f['VOICE_WINDOW'] < 10 || (int)$f['VOICE_WINDOW'] > 300) {
            $e['VOICE_WINDOW'] = 'Окно команды: от 10 до 300 секунд.';
        } else {
            $f['VOICE_WINDOW'] = (int)$f['VOICE_WINDOW'];
        }
        $rcp = $this->tgRecipients();
        if (!isset($rcp[$f['TG_TO']])) {
            $f['TG_TO'] = 'all';
        }
        if (($f['TG_RING'] || $f['TG_MISSED'] || $f['TG_DOOR']) && !$this->tgAvailable()) {
            $e['TG'] = 'Модуль telegram не найден. Снимите галочки или установите модуль.';
        }
        if (!preg_match('/^\d{1,3}$/', (string)$f['SNAP_KEEP']) || (int)$f['SNAP_KEEP'] < 5 || (int)$f['SNAP_KEEP'] > 500) {
            $e['SNAP_KEEP'] = 'Число снимков: от 5 до 500.';
        } else {
            $f['SNAP_KEEP'] = (int)$f['SNAP_KEEP'];
        }
        return $e;
    }

    function ajax($op)
    {
        if ($op === 'photo') {
            $file = $this->snapshotFile($this->photoUrl((string)gr('name')));
            $this->cleanOutput();
            header('Cache-Control: private, no-store');
            if (!$file) { http_response_code(404); exit; }
            header('Content-Type: image/jpeg');
            readfile($file);
            exit;
        }
        if ($op == 'live') {
            $jpg = $this->isConfigured() ? $this->fetchSnapshot() : '';
            $this->cleanOutput();
            if ($jpg === '') {
                header('HTTP/1.1 503 Service Unavailable');
                exit;
            }
            header('Content-Type: image/jpeg');
            header('Cache-Control: no-store');
            echo $jpg;
            exit;
        }

        $res = array('ok' => 0, 'msg' => 'Неизвестная команда.');
        if ($op == 'state') {
            $res = $this->ajaxState();
        } elseif ($op == 'test') {
            $cfg = $this->config;
            $cfg['HOST'] = rtrim(preg_replace('~^https?://~i', '', gr('host')), '/');
            $cfg['USER'] = gr('user');
            $pass = gr('pass', 'raw');
            if (is_string($pass) && $pass !== '') {
                $cfg['PASS'] = $pass;
            }
            $res = $this->testLink($cfg);
        } elseif ($op == 'snapshot') {
            if (!$this->isConfigured()) {
                $res = array('ok' => 0, 'msg' => 'Сначала укажите адрес, логин и пароль панели.');
            } else {
                $url = $this->saveSnapshot(0, 'manual');
                if ($url != '') {
                    $res = array('ok' => 1, 'msg' => 'Снимок получен.', 'url' => $url);
                } else {
                    $res = array('ok' => 0, 'msg' => 'Панель не отдала снимок. Проверьте связь.');
                }
            }
        } elseif ($op == 'events') {
            $res = array('ok' => 1, 'today' => date('Y-m-d'), 'events' => $this->eventsList(self::EVENTS_LIMIT));
        } elseif ($op == 'diag') {
            $res = $this->ajaxDiag();
        } elseif ($op == 'tgtest') {
            if (!$this->isConfigured()) {
                $res = array('ok' => 0, 'msg' => 'Сначала укажите адрес, логин и пароль панели.');
            } else {
                $res = $this->telegramSend('test', $this->saveSnapshot(0, 'test'), '');
            }
        } elseif ($op == 'open') {
            if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] == 'POST') {
                $res = $this->openDoor(gr('channel'));
            } else {
                $res = array('ok' => 0, 'msg' => 'Команда открытия принимается только из интерфейса модуля.');
            }
        } elseif ($op == 'saytest') {
            $text = trim($this->config['SAY_RING']);
            if ($text == '') {
                $res = array('ok' => 0, 'msg' => 'Фраза для звонка пуста. Заполните её в настройках.');
            } else {
                say($text, (int)$this->config['SAY_LEVEL']);
                $res = array('ok' => 1, 'msg' => 'Фраза отправлена на озвучку.');
            }
        }
        $this->cleanOutput();
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($res);
        exit;
    }

    function cleanOutput()
    {
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
    }

    function ajaxState()
    {
        $o = self::OBJECT_NAME . '.';
        $run = (int)getGlobal(self::CYCLE_VAR);
        $events = $this->eventsList(12);
        return array(
            'ok' => 1,
            'enabled' => $this->config['ENABLED'] ? 1 : 0,
            'configured' => $this->isConfigured() ? 1 : 0,
            'host' => (string)$this->config['HOST'],
            'cycle' => ($run > 0 && (time() - $run) < 60) ? 1 : 0,
            'online' => (int)getGlobal($o . 'online'),
            'linkError' => (string)getGlobal($o . 'linkError'),
            'status' => (string)getGlobal($o . 'status'),
            'lastCall' => (string)getGlobal($o . 'lastCall'),
            'lastOutcome' => (string)getGlobal($o . 'lastOutcome'),
            'lastAnswered' => (int)getGlobal($o . 'lastAnswered'),
            'lastSnapshot' => $this->snapshotFile(getGlobal($o . 'lastSnapshot')) != '' ? $this->photoUrl(basename($this->snapshotFile(getGlobal($o . 'lastSnapshot')))) : '',
            'lastDoorOpen' => (string)getGlobal($o . 'lastDoorOpen'),
            'lastDoorMethod' => (string)getGlobal($o . 'lastDoorMethod'),
            'ringText' => trim($this->config['SAY_RING']) != '' ? 1 : 0,
            'debug' => $this->config['DEBUG'] ? 1 : 0,
            'today' => date('Y-m-d'),
            'version' => self::VERSION,
            'locks' => $this->lockList(),
            'voice' => $this->voiceInfo(),
            'events' => $events
        );
    }

    function eventsList($limit)
    {
        $rows = SQLSelect("SELECT ID, ADDED, TYPE, TITLE, SNAPSHOT FROM dahuavto_events ORDER BY ID DESC LIMIT " . (int)$limit);
        if (!is_array($rows)) {
            return array();
        }
        foreach ($rows as $k => $r) {
            if ($r['SNAPSHOT'] != '') {
                $file = $this->snapshotFile($r['SNAPSHOT']);
                $rows[$k]['SNAPSHOT'] = $file ? $this->photoUrl(basename($file)) : '';
            }
        }
        return $rows;
    }

    /**
     * Maps a stored snapshot URL to a file inside the snapshot directory.
     * @return string full path or '' if the file is gone or the name is not ours
     */
    function photoDir()
    {
        $base = defined('DAHUAVTO_PHOTO_DIR') ? DAHUAVTO_PHOTO_DIR :
            dirname(rtrim($this->rootDir(), '/\\\\')) . '/dahuavto-private-' . substr(sha1($this->rootDir()), 0, 10);
        return rtrim($base, '/\\\\') . '/';
    }

    function photoUrl($name)
    {
        return $this->webRoot() . 'admin.php?pd=dahuavto&dv_op=photo&name=' . rawurlencode($name);
    }

    function snapshotFile($url)
    {
        $query = array();
        parse_str((string)parse_url((string)$url, PHP_URL_QUERY), $query);
        $name = isset($query['name']) ? $query['name'] : basename((string)parse_url((string)$url, PHP_URL_PATH));
        if (!is_string($name) || !preg_match('/^(?:[0-9]{8}_[0-9]{6}_[a-f0-9]+|manual|test)\\.jpg$/D', $name)) {
            return '';
        }
        $file = $this->photoDir() . $name;
        return is_file($file) ? $file : '';

    }

    function testLink($cfg)
    {
        if ($cfg['HOST'] == '' || $cfg['USER'] == '' || $cfg['PASS'] == '') {
            return array('ok' => 0, 'msg' => 'Заполните адрес, логин и пароль.');
        }
        if (!preg_match('/^[a-z0-9]([a-z0-9\.\-]*[a-z0-9])?(:\d{1,5})?$/i', $cfg['HOST'])) {
            return array('ok' => 0, 'msg' => 'Адрес записан неверно.');
        }
        $r = $this->panelGet('/cgi-bin/magicBox.cgi?action=getDeviceType', 4, $cfg);
        if ($r['code'] == 401) {
            return array('ok' => 0, 'msg' => 'Панель отклонила логин или пароль.');
        }
        if ($r['code'] == 0) {
            return array('ok' => 0, 'msg' => 'Панель не отвечает. Проверьте адрес и питание.');
        }
        if ($r['code'] == 200 && preg_match('/type=([^\r\n]+)/', $r['body'], $m)) {
            return array('ok' => 1, 'msg' => 'Панель на связи, модель ' . trim($m[1]) . '.');
        }
        return array('ok' => 0, 'msg' => 'Устройство ответило (HTTP ' . $r['code'] . '), но на панель Dahua не похоже.');
    }

    function lockList()
    {
        $list = array(array('ch' => 1, 'name' => (string)$this->config['LOCK1_NAME']));
        if ($this->config['LOCK2_NAME'] != '') {
            $list[] = array('ch' => 2, 'name' => (string)$this->config['LOCK2_NAME']);
        }
        return $list;
    }

    function openDoor($channel)
    {
        if (!in_array($channel, array(1, '1', 2, '2'), true) ||
            !in_array((int)$channel, array_column($this->lockList(), 'ch'), true)) {
            return array('ok' => 0, 'msg' => 'Указан неизвестный или отключённый замок.');
        }
        if (!$this->isConfigured()) {
            return array('ok' => 0, 'msg' => 'Сначала укажите адрес, логин и пароль панели.');
        }
        $r = $this->panelGet('/cgi-bin/accessControl.cgi?action=openDoor&channel=' . $channel . '&UserID=101&Type=Remote', 4);
        if (!$r['errno'] && $r['code'] == 200 && trim($r['body']) === 'OK') {
            return array('ok' => 1, 'msg' => 'Панель приняла команду открытия.');
        }
        if ($r['code'] == 401) {
            return array('ok' => 0, 'msg' => 'Панель отклонила логин или пароль.');
        }
        if ($r['code'] == 0) {
            return array('ok' => 0, 'msg' => 'Подтверждение от панели не получено.');
        }
        return array('ok' => 0, 'msg' => 'Панель не приняла команду (HTTP ' . $r['code'] . '). Результат открытия неизвестен.');
    }

    // ---------------------------------------------------------------
    // Flag device: a MajorDoMo simple device (relay) switched by Alice
    // or any other source; "on" is the command to open the door
    // ---------------------------------------------------------------

    function flagDevices()
    {
        $rows = SQLSelect("SELECT TITLE, LINKED_OBJECT FROM devices WHERE TYPE = 'relay' AND LINKED_OBJECT != '' ORDER BY TITLE");
        return is_array($rows) ? $rows : array();
    }

    function flagTitle($object)
    {
        $row = SQLSelectOne("SELECT TITLE FROM devices WHERE LINKED_OBJECT = '" . DBSafe($object) . "'");
        return (is_array($row) && isset($row['TITLE'])) ? (string)$row['TITLE'] : '';
    }

    function flagValue($object)
    {
        return ((string)getGlobal($object . '.status') === '1') ? 1 : 0;
    }

    function voiceInfo()
    {
        $object = (string)$this->config['VOICE_DEVICE'];
        $info = array('enabled' => $object != '' ? 1 : 0, 'found' => 0, 'title' => '', 'value' => 0, 'updated' => '', 'window' => (int)$this->config['VOICE_WINDOW']);
        if ($object != '') {
            $title = $this->flagTitle($object);
            if ($title != '') {
                $info['found'] = 1;
                $info['title'] = $title;
                $info['value'] = $this->flagValue($object);
                $upd = (int)getGlobal($object . '.updated');
                if ($upd > 0) {
                    $info['updated'] = date('Y-m-d H:i:s', $upd);
                }
            }
        }
        return $info;
    }

    function voicePoll($now)
    {
        $object = (string)$this->config['VOICE_DEVICE'];
        if ($object == '' || !$this->isConfigured()) {
            $this->flagSeen = null;
            return;
        }
        $val = $this->flagValue($object);
        $prev = $this->flagSeen;
        $this->flagSeen = $val;
        if ($val == 0) {
            $this->flagResetTries = 0;
            return;
        }
        if ($prev === 0) {
            // fresh off -> on: this is the command
            $this->voiceCommand($now);
            $this->flagResetTries = 0;
            $this->flagReset($object);
        } elseif (($now - $this->flagResetAt) >= 30 && $this->flagResetTries < 5) {
            // stale "on" (cycle start or a reset that did not work): switch off, never open
            $this->flagReset($object);
            if ($this->flagResetTries == 5) {
                $this->addEvent('voice', 'Флажок не выключается. Проверьте устройство');
            }
        }
    }

    function voiceCommand($now)
    {
        $window = max(10, (int)$this->config['VOICE_WINDOW']);
        $active = ($this->call['status'] != 'idle') || ($this->lastRingAt && ($now - $this->lastRingAt) <= $window);
        if (!$active) {
            $this->addEvent('voice', 'Команда открытия отклонена: звонка нет');
            $this->speak($this->config['SAY_DENY'], 1);
            return;
        }
        if (($now - $this->lastVoiceOpen) < 5) {
            return;
        }
        $this->lastVoiceOpen = $now;
        $r = $this->openDoor((int)$this->config['VOICE_LOCK']);
        if ($r['ok']) {
            $this->addEvent('voice', 'Панель приняла команду открытия');
        } else {
            $this->addEvent('voice', $r['msg']);
            $this->speak($r['msg'], 1);
        }
    }

    function flagReset($object)
    {
        $this->flagResetAt = time();
        $this->flagResetTries++;
        // direct property write: does not depend on the HTTP method call,
        // linked modules (yadevices etc.) still get the change
        setGlobal($object . '.status', 0);
    }

    function callObjectMethod($name, $params = array())
    {
        if (function_exists('callMethodSafe')) {
            callMethodSafe($name, $params);
        } else {
            callMethod($name, $params);
        }
    }

    // ---------------------------------------------------------------
    // Telegram (through the telegram module)
    // ---------------------------------------------------------------

    function tgAvailable()
    {
        return file_exists(DIR_MODULES . 'telegram/telegram.class.php');
    }

    function tgRecipients()
    {
        $list = array('all' => 'Все пользователи', 'admin' => 'Администраторы');
        if ($this->tgAvailable()) {
            $t = SQLSelectOne("SHOW TABLES LIKE 'tlg_user'");
            if (!empty($t)) {
                $rows = SQLSelect("SELECT NAME, USER_ID FROM tlg_user ORDER BY NAME");
                if (is_array($rows)) {
                    foreach ($rows as $r) {
                        if ((string)$r['USER_ID'] != '' && (string)$r['USER_ID'] != '0') {
                            $list[(string)$r['USER_ID']] = (string)$r['NAME'];
                        }
                    }
                }
            }
        }
        return $list;
    }

    /**
     * Queues a Telegram message; it is sent in a separate web request,
     * so a slow or dead Telegram never delays the call handling.
     */
    function notifyTelegram($type, $snapshot, $text = '')
    {
        if (empty($this->config['TG_' . strtoupper($type)])) {
            return;
        }
        $this->callObjectMethod(self::OBJECT_NAME . '.notifyTelegram', array('type' => $type, 'snapshot' => $snapshot, 'text' => $text));
    }

    function telegramSend($type, $snapshot, $text)
    {
        if (!$this->tgAvailable()) {
            return array('ok' => 0, 'msg' => 'Модуль telegram не найден.');
        }
        $titles = array('ring' => 'Звонок в дверь', 'missed' => 'Пропущенный звонок', 'door' => 'Дверь открыта', 'test' => 'Проверка уведомлений домофона');
        if ($text == '') {
            $text = isset($titles[$type]) ? $titles[$type] : 'Домофон';
        }
        $text .= ', ' . date('H:i');

        $file = $this->snapshotFile($snapshot);

        include_once(DIR_MODULES . 'telegram/telegram.class.php');
        if (!class_exists('telegram')) {
            return array('ok' => 0, 'msg' => 'Модуль telegram не загрузился.');
        }
        $tg = new telegram();
        $to = (string)$this->config['TG_TO'];
        if ($file != '') {
            if ($to == 'admin') {
                $tg->sendImageToAdmin($file, $text);
            } elseif ($to == 'all' || $to == '') {
                $tg->sendImageToAll($file, $text);
            } else {
                $tg->sendImageToUser($to, $file, $text);
            }
        } else {
            if ($to == 'admin') {
                $tg->sendMessageToAdmin($text);
            } elseif ($to == 'all' || $to == '') {
                $tg->sendMessageToAll($text);
            } else {
                $tg->sendMessageToUser($to, $text);
            }
        }
        return array('ok' => 1, 'msg' => 'Сообщение передано модулю telegram' . ($file != '' ? ' вместе со снимком.' : ' без снимка: панель его не отдала.'));
    }

    // ---------------------------------------------------------------
    // Diagnostics: cycle counters live in RAM (/dev/shm), not on the disk
    // ---------------------------------------------------------------

    function diagFile()
    {
        $dir = (is_dir('/dev/shm') && is_writable('/dev/shm')) ? '/dev/shm' : sys_get_temp_dir();
        return $dir . '/dahuavto_diag.json';
    }

    function writeDiag($now)
    {
        $file = $this->diagFile();
        // outside RAM storage write rarely
        $period = (strpos($file, '/dev/shm/') === 0) ? 5 : 60;
        if (($now - $this->lastDiag) < $period) {
            return;
        }
        $this->lastDiag = $now;
        $data = array(
            'saved' => $now,
            'started' => $this->cycleStarted,
            'streamSince' => !empty($this->props['online']) ? $this->streamSince : 0,
            'connects' => $this->connects,
            'lastData' => $this->lastData,
            'lastParsed' => $this->lastParsed,
            'status' => $this->call['status'],
            'recent' => $this->recent
        );
        @file_put_contents($file, json_encode($data));
        @chmod($file, 0644);
    }

    function ajaxDiag()
    {
        $o = self::OBJECT_NAME . '.';
        $run = (int)getGlobal(self::CYCLE_VAR);
        $diag = array();
        $raw = @file_get_contents($this->diagFile());
        if ($raw) {
            $tmp = json_decode($raw, true);
            if (is_array($tmp)) {
                $diag = $tmp;
            }
        }
        $files = glob($this->photoDir() . '*.jpg');
        $size = 0;
        if (is_array($files)) {
            foreach ($files as $f) {
                $size += (int)@filesize($f);
            }
        } else {
            $files = array();
        }
        $cnt = SQLSelectOne("SELECT COUNT(*) AS TOTAL FROM dahuavto_events");
        return array(
            'ok' => 1,
            'now' => time(),
            'version' => self::VERSION,
            'php' => PHP_VERSION,
            'cycleRun' => $run,
            'online' => (int)getGlobal($o . 'online'),
            'linkError' => (string)getGlobal($o . 'linkError'),
            'diag' => $diag,
            'snapshots' => count($files),
            'snapshotsKb' => (int)round($size / 1024),
            'events' => isset($cnt['TOTAL']) ? (int)$cnt['TOTAL'] : 0,
            'voice' => $this->voiceInfo(),
            'telegram' => $this->tgAvailable() ? 1 : 0,
            'debug' => $this->config['DEBUG'] ? 1 : 0
        );
    }

    // ---------------------------------------------------------------
    // Panel HTTP
    // ---------------------------------------------------------------

    function closeCurl($ch)
    {
        // curl_close() is a no-op since PHP 8.0
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch);
        }
    }

    function panelGet($path, $timeout, $cfg = null)
    {
        if ($cfg === null) {
            $cfg = $this->config;
        }
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, 'http://' . $cfg['HOST'] . $path);
        curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_DIGEST);
        curl_setopt($ch, CURLOPT_USERPWD, $cfg['USER'] . ':' . $cfg['PASS']);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
        $body = curl_exec($ch);
        $res = array(
            'errno' => curl_errno($ch),
            'code' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'body' => is_string($body) ? $body : ''
        );
        $this->closeCurl($ch);
        return $res;
    }

    /**
     * One JSON-RPC request to the panel (Dahua RPC2 over HTTP).
     * @return array decoded answer, empty on failure
     */
    function panelRpc($path, $method, $params, $session, $id)
    {
        $body = array('method' => $method, 'params' => $params ? $params : new stdClass(), 'id' => $id);
        $headers = array('Content-Type: application/json');
        if ($session != '') {
            $body['session'] = $session;
            $headers[] = 'Cookie: DWebClientSessionID=' . $session . '; WebClientSessionID=' . $session;
        }
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, 'http://' . $this->config['HOST'] . $path);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
        curl_setopt($ch, CURLOPT_TIMEOUT, 3);
        $raw = curl_exec($ch);
        $this->closeCurl($ch);
        $res = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($res) ? $res : array();
    }

    /**
     * Ends the ringing call on the panel, so the monitor stops ringing too.
     * The HTTP CGI has no such command; the panel accepts it through RPC2.
     */
    function hangupCall()
    {
        $user = (string)$this->config['USER'];
        $first = $this->panelRpc('/RPC2_Login', 'global.login', array('userName' => $user, 'password' => '', 'clientType' => 'Web3.0'), '', 1);
        $session = isset($first['session']) ? (string)$first['session'] : '';
        $p = (isset($first['params']) && is_array($first['params'])) ? $first['params'] : array();
        if ($session == '' || !isset($p['random'])) {
            return false;
        }
        $realm = isset($p['realm']) ? $p['realm'] : '';
        $hash = strtoupper(md5($user . ':' . $p['random'] . ':' . strtoupper(md5($user . ':' . $realm . ':' . $this->config['PASS']))));
        $second = $this->panelRpc('/RPC2_Login', 'global.login', array(
            'userName' => $user,
            'password' => $hash,
            'clientType' => 'Web3.0',
            'authorityType' => isset($p['encryption']) ? $p['encryption'] : 'Default',
            'passwordType' => 'Default'
        ), $session, 2);
        if (empty($second['result'])) {
            return false;
        }
        $res = $this->panelRpc('/RPC2', 'console.runCmd', array('command' => 'hc'), $session, 3);
        $this->panelRpc('/RPC2', 'global.logout', array(), $session, 4);
        return !(isset($res['result']) && $res['result'] === false) && !empty($res);
    }

    function fetchSnapshot()
    {
        $r = $this->panelGet('/cgi-bin/snapshot.cgi', 3);
        if ($r['errno'] == 0 && $r['code'] == 200 && strlen($r['body']) > 1000 && substr($r['body'], 0, 2) === "\xFF\xD8") {
            return $r['body'];
        }
        return '';
    }

    function saveSnapshot($retry, $fixedName = '')
    {
        $jpg = $this->fetchSnapshot();
        if ($jpg === '' && $retry) {
            sleep(1);
            $jpg = $this->fetchSnapshot();
        }
        if ($jpg === '') {
            return '';
        }
        return $this->storePhoto($jpg, $fixedName);
    }

    function storePhoto($jpg, $fixedName = '')
    {
        $dir = $this->photoDir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        if ($fixedName != '') {
            // manual and test pictures: one file, overwritten, not counted in the rotation
            $name = $fixedName . '.jpg';
            if (@file_put_contents($dir . $name, $jpg) === false) {
                return '';
            }
            @chmod($dir . $name, 0660);
            return $this->photoUrl($name) . '&t=' . time();
        }
        // the directory is served without the panel login, so names must not be guessable
        $name = date('Ymd_His') . '_' . substr(md5(uniqid((string)mt_rand(), true)), 0, 8) . '.jpg';
        if (@file_put_contents($dir . $name, $jpg) === false) {
            return '';
        }
        @chmod($dir . $name, 0660);
        $this->cleanSnapshots($dir);
        return $this->photoUrl($name);
    }

    function migratePhotos()
    {
        $legacy = $this->rootDir() . self::SNAP_DIR;
        $dir = $this->photoDir();
        if (!is_dir($legacy)) return;
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) return;
        foreach ((array)glob($legacy . '*.jpg') as $old) {
            if ($old && @rename($old, $dir . basename($old))) {
                @chmod($dir . basename($old), 0660);
            }
        }
    }

    function cleanSnapshots($dir)
    {
        $keep = max(5, (int)$this->config['SNAP_KEEP']);
        $files = glob($dir . '2*.jpg');
        if (!is_array($files) || count($files) <= $keep) {
            return;
        }
        sort($files);
        $drop = count($files) - $keep;
        for ($i = 0; $i < $drop; $i++) {
            @unlink($files[$i]);
        }
    }

    // ---------------------------------------------------------------
    // Object, journal, notifications
    // ---------------------------------------------------------------

    function setProp($name, $value)
    {
        // write only real changes to spare the storage
        if (array_key_exists($name, $this->props) && (string)$this->props[$name] === (string)$value) {
            return;
        }
        $this->props[$name] = $value;
        setGlobal(self::OBJECT_NAME . '.' . $name, $value);
    }

    function addEvent($type, $title, $snapshot = '')
    {
        $rec = array(
            'ADDED' => date('Y-m-d H:i:s'),
            'TYPE' => $type,
            'TITLE' => $title,
            'SNAPSHOT' => $snapshot
        );
        $id = (int)SQLInsert('dahuavto_events', $rec);
        if ($id > self::EVENTS_LIMIT) {
            SQLExec("DELETE FROM dahuavto_events WHERE ID <= " . ($id - self::EVENTS_LIMIT));
        }
        return $id;
    }

    function fire($method, $params = array())
    {
        $this->callObjectMethod(self::OBJECT_NAME . '.' . $method, $params);
    }

    function isQuiet()
    {
        $from = $this->config['QUIET_FROM'];
        $to = $this->config['QUIET_TO'];
        if ($from == '' || $to == '' || $from == $to) {
            return false;
        }
        $now = date('H:i');
        if ($from < $to) {
            return ($now >= $from && $now < $to);
        }
        return ($now >= $from || $now < $to); // over midnight
    }

    function speak($text, $force = 0)
    {
        $text = trim((string)$text);
        if ($text == '' || (!$force && $this->isQuiet())) {
            return;
        }
        say($text, (int)$this->config['SAY_LEVEL']);
    }

    function debug($msg)
    {
        if (!empty($this->config['DEBUG'])) {
            DebMes($msg, 'dahuavto');
        }
    }

    // ---------------------------------------------------------------
    // Cycle
    // ---------------------------------------------------------------

    function runCycle()
    {
        $this->loadConfig();
        $this->cfgSig = $this->configSig();
        $this->migratePhotos();
        $this->cycleStarted = time();
        $this->initState();
        $backoff = 5;

        while (1) {
            $this->cfgChanged = 0;
            if ($this->tick() == 'reboot') {
                return;
            }

            if (!$this->isConfigured()) {
                $this->resetCall();
                $this->linkLostAt = 0;
                $this->setProp('online', 0);
                $this->setProp('linkError', $this->config['ENABLED'] ? 'Не заданы адрес, логин или пароль панели.' : 'Модуль выключен в настройках.');
                if ($this->waitSec(3600) == 'reboot') {
                    return;
                }
                continue;
            }

            $reason = $this->listen();
            $this->lastRingAt = 0;
            if ($this->call['status'] != 'idle') {
                $this->setProp('lastOutcome', 'interrupted');
                $this->addEvent('link', 'Связь прервана во время звонка');
                $this->resetCall();
            }
            if ($reason == 'reboot') {
                return;
            }
            if ($reason == 'config') {
                continue;
            }
            if ($this->streamOk && (time() - $this->streamSince) > 30) {
                $backoff = 5;
            }
            if ($reason == 'auth') {
                // do not retry with a rejected password: the panel locks the account
                $this->setLink(0, 'Панель отклонила логин или пароль. Исправьте их в настройках.');
                if ($this->waitSec(3600) == 'reboot') {
                    return;
                }
                continue;
            }
            if ($reason == 'http') {
                $this->setLink(0, 'Панель ответила ошибкой HTTP ' . $this->streamCode . '.');
            } else {
                $this->setLink(0, 'Панель не отвечает. Проверьте адрес, сеть и питание.');
            }
            if ($this->waitSec($backoff) == 'reboot') {
                return;
            }
            $backoff = min(60, $backoff * 2);
        }
    }

    function initState()
    {
        foreach (array('status', 'online', 'linkError', 'lastCall', 'lastOutcome', 'lastAnswered', 'lastSnapshot', 'lastDoorOpen', 'lastDoorMethod') as $p) {
            $this->props[$p] = getGlobal(self::OBJECT_NAME . '.' . $p);
        }
        if (in_array($this->props['status'], array('ring', 'talk'), true)) {
            $this->setProp('lastOutcome', 'interrupted');
        }
        // a call cannot survive a restart
        $this->resetCall();
        $this->setProp('online', 0);
    }

    function resetCall()
    {
        $this->call = array('status' => 'idle', 'started' => 0, 'answered' => 0, 'answeredAt' => 0, 'pendingEnd' => 0, 'opened' => 0, 'snapshot' => '');
        $this->setProp('status', 'idle');
    }

    /**
     * Housekeeping, at most once per second.
     * @return string '' | 'reboot' | 'config'
     */
    function tick()
    {
        $now = time();
        if ($now == $this->lastTick) {
            return $this->cfgChanged ? 'config' : '';
        }
        $this->lastTick = $now;

        if ($now - $this->lastRun >= 10) {
            $this->lastRun = $now;
            setGlobal(self::CYCLE_VAR, $now, 1);
            $this->loadConfig();
            $sig = $this->configSig();
            if ($sig != $this->cfgSig) {
                $this->cfgSig = $sig;
                $this->cfgChanged = 1;
                $this->flagSeen = null;
                $this->flagResetAt = 0;
            }
        }

        $this->callTimers($now);
        $this->voicePoll($now);
        $this->writeDiag($now);

        if ($this->linkLostAt && !$this->linkLostLogged && ($now - $this->linkLostAt) >= self::LOST_LOG_DELAY) {
            $this->linkLostLogged = 1;
            $this->addEvent('link', 'Нет связи с панелью');
        }

        $reboot = function_exists('isRebootRequired') ? isRebootRequired() : file_exists('./reboot');
        if ($reboot) {
            return 'reboot';
        }
        return $this->cfgChanged ? 'config' : '';
    }

    function waitSec($seconds)
    {
        for ($i = 0; $i < $seconds; $i++) {
            sleep(1);
            $this->pumpPhotos();
            $sig = $this->tick();
            if ($sig != '') {
                return $sig;
            }
        }
        return '';
    }

    function setLink($online, $error)
    {
        $this->setProp('online', $online ? 1 : 0);
        $this->setProp('linkError', $error);
        if ($online) {
            if ($this->linkLostLogged) {
                $this->addEvent('link', 'Связь с панелью восстановлена');
            }
            $this->linkLostAt = 0;
            $this->linkLostLogged = 0;
        } elseif (!$this->linkLostAt) {
            $this->linkLostAt = time();
        }
    }

    /**
     * Holds the event stream open until it breaks.
     * @return string 'reboot' | 'config' | 'auth' | 'http' | 'lost'
     */
    function listen()
    {
        $this->buf = '';
        $this->boundary = '--myboundary';
        $this->streamOk = 0;
        $this->streamCode = 0;
        $this->abortReason = '';
        $cfg = $this->config;

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, 'http://' . $cfg['HOST'] . '/cgi-bin/eventManager.cgi?action=attach&codes=[All]&heartbeat=5');
        curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_DIGEST);
        curl_setopt($ch, CURLOPT_USERPWD, $cfg['USER'] . ':' . $cfg['PASS']);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_TIMEOUT, 0);
        // heartbeat comes every 5 s; 20 s of silence means a dead link
        curl_setopt($ch, CURLOPT_LOW_SPEED_LIMIT, 1);
        curl_setopt($ch, CURLOPT_LOW_SPEED_TIME, 20);
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($handle, $line) {
            if (stripos($line, 'Content-Type:') === 0 && preg_match('/boundary\s*=\s*(?:"([^"]+)"|([^;\s]+))/i', $line, $match)) {
                $this->boundary = '--' . ($match[1] !== '' ? $match[1] : $match[2]);
            }
            return strlen($line);
        });
        curl_setopt($ch, CURLOPT_WRITEFUNCTION, array($this, 'onStreamData'));
        curl_setopt($ch, CURLOPT_NOPROGRESS, false);
        curl_setopt($ch, CURLOPT_PROGRESSFUNCTION, array($this, 'onStreamTick'));
        $stream = curl_multi_init();
        curl_multi_add_handle($stream, $ch);
        do {
            $rc = curl_multi_exec($stream, $running);
            $this->pumpPhotos();
            if ($running && $rc === CURLM_OK && curl_multi_select($stream, 0.1) < 0) usleep(10000);
        } while ($running && ($rc === CURLM_OK || $rc === CURLM_CALL_MULTI_PERFORM));
        curl_multi_remove_handle($stream, $ch);
        curl_multi_close($stream);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $this->closeCurl($ch);

        if ($this->abortReason != '') {
            return $this->abortReason;
        }
        if ($code == 401) {
            return 'auth';
        }
        if ($code != 0 && $code != 200) {
            $this->streamCode = $code;
            return 'http';
        }
        return 'lost';
    }

    function onStreamData($ch, $data)
    {
        if (!$this->streamOk) {
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($code != 200) {
                $this->streamCode = $code;
                $this->abortReason = ($code == 401) ? 'auth' : 'http';
                return 0;
            }
            $this->streamOk = 1;
            $this->streamSince = time();
            $this->connects++;
            $this->setLink(1, '');
        }
        $this->lastData = time();
        $this->feed($data);
        return strlen($data);
    }

    function onStreamTick($ch, $dlTotal = 0, $dlNow = 0, $ulTotal = 0, $ulNow = 0)
    {
        $sig = $this->tick();
        if ($sig != '') {
            $this->abortReason = $sig;
            return 1;
        }
        return 0;
    }

    /**
     * Splits the multipart stream into parts using Content-Length,
     * so an event is handled as soon as its body has arrived.
     */
    function feed($chunk)
    {
        $this->buf .= $chunk;
        while (1) {
            $p = strpos($this->buf, $this->boundary);
            if ($p === false) {
                if (strlen($this->buf) > 64) {
                    $this->buf = substr($this->buf, -64);
                }
                return;
            }
            if (!preg_match('/\r?\n\r?\n/', $this->buf, $m, PREG_OFFSET_CAPTURE, $p)) {
                break;
            }
            $headEnd = $m[0][1];
            $bodyStart = $headEnd + strlen($m[0][0]);
            $head = substr($this->buf, $p, $headEnd - $p);
            if (!preg_match('/Content-Length:\s*(\d+)/i', $head, $lm)) {
                $next = strpos($this->buf, "\n" . $this->boundary, $bodyStart);
                if ($next === false) {
                    break;
                }
                $this->handlePart(substr($this->buf, $bodyStart, $next - $bodyStart));
                $this->buf = substr($this->buf, $next + 1);
                continue;
            }
            $len = (int)$lm[1];
            if (strlen($this->buf) < $bodyStart + $len) {
                break;
            }
            $body = substr($this->buf, $bodyStart, $len);
            $this->buf = substr($this->buf, $bodyStart + $len);
            $this->handlePart($body);
        }
        if (strlen($this->buf) > 262144) {
            $this->buf = '';
        }
    }

    function handlePart($body)
    {
        $body = trim($body);
        if ($body === 'Heartbeat') {
            $this->lastParsed = time();
            return;
        }
        if ($body == '') {
            return;
        }
        if (!preg_match('/^Code=([^;]+);action=([^;]+);index=[^;]*(?:;data=(.*))?$/s', $body, $m)) {
            return;
        }
        $code = trim($m[1], '_');
        $action = $m[2];
        $data = array();
        if (isset($m[3]) && $m[3] != '') {
            $tmp = json_decode($m[3], true);
            if (is_array($tmp)) {
                $data = $tmp;
            }
        }
        $this->lastParsed = time();
        $this->handleEvent($code, $action, $data);
    }

    function handleEvent($code, $action, $data)
    {
        if (in_array($code, array('SIPRegisterResult', 'UpdateFile', 'DGSErrorReport', 'NewFile', 'InterVideoAccess', 'TimeChange', 'NTPAdjustTime', 'RtspSessionDisconnect'))) {
            return;
        }
        $this->debug('event ' . $code . ' ' . $action . ' ' . json_encode($data));
        $this->recent[] = array('t' => time(), 'code' => $code, 'action' => $action);
        if (count($this->recent) > 20) {
            array_shift($this->recent);
        }

        $status = $this->call['status'];

        if ($code == 'Invite') {
            if ($status == 'idle') {
                $this->startRing();
            }
            return;
        }

        if ($code == 'CallNoAnswer') {
            // explicit "nobody answered" from the panel
            if ($status == 'ring') {
                $this->endCall();
            }
            return;
        }

        if ($code == 'CallSnap') {
            $cs = isset($data['CallStatus']) ? (int)$data['CallStatus'] : 0;
            $ch0 = (isset($data['ChannelStates']) && is_array($data['ChannelStates']) && isset($data['ChannelStates'][0])) ? $data['ChannelStates'][0] : '';
            if ($cs == 3 || $ch0 == 'TalkingState') {
                if ($status == 'ring') {
                    $this->answerCall();
                }
            } elseif ($cs == 7 || $ch0 == 'IdleState') {
                if ($status != 'idle') {
                    $this->endCall();
                }
            }
            return;
        }

        if ($code == 'DoTalkAction') {
            // on answer the panel also reports a hangup of the ringing leg,
            // so a hangup only starts a short wait for the "answered" state
            if (isset($data['Action']) && $data['Action'] == 'Hangup' && $status == 'ring' && !$this->call['pendingEnd']) {
                $this->call['pendingEnd'] = time();
            }
            return;
        }

        if ($code == 'AccessControl') {
            if (isset($data['Name']) && $data['Name'] == 'OpenDoor' && isset($data['Status']) && (int)$data['Status'] == 1) {
                $this->doorOpened($data);
            }
            return;
        }
    }

    function callTimers($now)
    {
        $status = $this->call['status'];
        if ($status == 'ring') {
            if ($this->call['pendingEnd'] && ($now - $this->call['pendingEnd']) >= self::HANGUP_GRACE) {
                $this->endCall();
            } elseif (($now - $this->call['started']) > self::RING_TIMEOUT) {
                $this->endCall();
            } else {
                // repeat the phrase while the panel keeps ringing
                $repeat = (int)$this->config['SAY_REPEAT'];
                if ($repeat > 0 && !$this->call['pendingEnd'] && !$this->call['opened'] && ($now - $this->lastSay) >= $repeat) {
                    $this->lastSay = $now;
                    $this->speak($this->config['SAY_RING']);
                }
            }
        } elseif ($status == 'talk') {
            if (($now - $this->call['answeredAt']) > self::TALK_TIMEOUT) {
                $this->endCall();
            }
        }
    }

    function startRing()
    {
        $now = time();
        $this->lastRingAt = $now;
        $this->call = array('status' => 'ring', 'started' => $now, 'answered' => 0, 'answeredAt' => 0, 'pendingEnd' => 0, 'opened' => 0, 'snapshot' => '');
        $this->setProp('status', 'ring');
        $this->setProp('lastCall', date('Y-m-d H:i:s', $now));
        $this->setProp('lastAnswered', 0);
        $this->setProp('lastOutcome', 'pending');

        // voice first: it is the main purpose of the module
        if (($now - $this->lastSay) >= self::SAY_GAP) {
            $this->lastSay = $now;
            $this->speak($this->config['SAY_RING']);
        }

        $this->setProp('lastSnapshot', '');
        $this->callEvent = $this->addEvent('ring', 'Звонок в дверь');
        $this->queuePhoto($this->callEvent, 'ring', 'onRing', array());
    }

    function queuePhoto($id, $type, $method, $params, $title = '')
    {
        $this->photoJobs[$id] = array('type' => $type, 'method' => $method, 'params' => $params,
            'title' => $title, 'handle' => null, 'tries' => 0, 'after' => 0, 'cfg' => $this->config,
            'callbacks' => array());
    }

    function pumpPhotos()
    {
        static $multi = null;
        if (!$this->photoJobs) return;
        if ($multi === null) $multi = curl_multi_init();
        foreach ($this->photoJobs as $id => &$job) {
            if ($job['handle'] || microtime(true) < $job['after']) continue;
            $cfg = $job['cfg'];
            $ch = curl_init('http://' . $cfg['HOST'] . '/cgi-bin/snapshot.cgi');
            curl_setopt_array($ch, array(CURLOPT_HTTPAUTH => CURLAUTH_DIGEST,
                CURLOPT_USERPWD => $cfg['USER'] . ':' . $cfg['PASS'], CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 3, CURLOPT_PRIVATE => (string)$id));
            $job['handle'] = $ch;
            $job['tries']++;
            curl_multi_add_handle($multi, $ch);
        }
        unset($job);
        do { $rc = curl_multi_exec($multi, $running); } while ($rc === CURLM_CALL_MULTI_PERFORM);
        while ($info = curl_multi_info_read($multi)) {
            $ch = $info['handle'];
            $id = (int)curl_getinfo($ch, CURLINFO_PRIVATE);
            $jpg = curl_multi_getcontent($ch);
            $ok = $info['result'] === CURLE_OK && curl_getinfo($ch, CURLINFO_HTTP_CODE) == 200 &&
                strlen((string)$jpg) > 1000 && substr($jpg, 0, 2) === "\xFF\xD8";
            curl_multi_remove_handle($multi, $ch);
            $this->closeCurl($ch);
            $job = $this->photoJobs[$id];
            if (!$ok && $job['type'] === 'ring' && $job['tries'] < 2) {
                $this->photoJobs[$id]['handle'] = null;
                $this->photoJobs[$id]['after'] = microtime(true) + 1;
                continue;
            }
            unset($this->photoJobs[$id]);
            $url = $ok ? $this->storePhoto($jpg) : '';
            if ($url !== '') SQLExec("UPDATE dahuavto_events SET SNAPSHOT='" . DBSafe($url) . "' WHERE ID=" . $id);
            if ($job['type'] === 'ring' && $id === $this->callEvent) {
                $this->setProp('lastSnapshot', $url);
                $this->call['snapshot'] = $url;
            }
            $this->notifyTelegram($job['type'], $url, $job['title']);
            $this->fire($job['method'], $job['params'] + array('snapshot' => $url));
            foreach ($job['callbacks'] as $callback) {
                if ($callback === 'onMissed') $this->notifyTelegram('missed', $url);
                $this->fire($callback, array('snapshot' => $url));
            }
        }
    }

    function callCallback($method, $snapshot)
    {
        if (isset($this->photoJobs[$this->callEvent])) {
            $this->photoJobs[$this->callEvent]['callbacks'][] = $method;
            return;
        }
        if ($method === 'onMissed') $this->notifyTelegram('missed', $snapshot);
        $this->fire($method, array('snapshot' => $snapshot));
    }

    function answerCall()
    {
        $this->call['status'] = 'talk';
        $this->call['answered'] = 1;
        $this->call['answeredAt'] = time();
        $this->call['pendingEnd'] = 0;
        $this->setProp('status', 'talk');
        $this->setProp('lastAnswered', 1);
        $this->addEvent('answer', 'Звонок принят');
        $this->callCallback('onAnswer', $this->call['snapshot']);
    }

    function endCall()
    {
        // a door opened during the ring means the visitor was let in: not a missed call
        $answered = $this->call['answered'] || $this->call['opened'];
        $snap = $this->call['snapshot'];
        $this->setProp('lastOutcome', $this->call['answered'] ? 'answered' : ($this->call['opened'] ? 'opened' : 'missed'));
        $this->resetCall();
        if ($answered) {
            $this->callCallback('onHangup', $snap);
            return;
        }
        $this->addEvent('missed', 'Пропущенный звонок', $snap);
        
        $this->speak($this->config['SAY_MISSED']);
        $this->callCallback('onMissed', $snap);
    }

    function doorOpened($data)
    {
        $method = isset($data['Method']) ? (int)$data['Method'] : -1;
        $names = array(
            0 => 'кодом',
            1 => 'картой',
            4 => 'с монитора или из приложения',
            5 => 'кнопкой выхода',
            6 => 'по отпечатку',
            15 => 'по лицу'
        );
        $how = isset($names[$method]) ? $names[$method] : 'способ ' . $method;
        $this->setProp('lastDoorOpen', date('Y-m-d H:i:s'));
        $this->setProp('lastDoorMethod', $how);
        if ($this->call['status'] == 'ring') {
            // the panel keeps ringing after a remote unlock; stop announcing it
            $this->call['opened'] = 1;
            $this->setProp('lastAnswered', 1);
            if (!empty($this->config['HANGUP_ON_OPEN']) && !$this->hangupCall()) {
                $this->debug('hangup after door open was not accepted by the panel');
            }
        }
        $title = 'Дверь открыта ' . $how;
        $id = $this->addEvent('door', $title);
        $this->speak($this->config['SAY_DOOR']);
        $this->queuePhoto($id, 'door', 'onDoorOpen', array('method' => $method, 'how' => $how), $title);
    }

    // ---------------------------------------------------------------
    // Install
    // ---------------------------------------------------------------

    function install($data = '')
    {
        parent::install();
        $this->migratePhotos();

        addClass(self::CLASS_NAME);
        foreach (array('status', 'online', 'linkError', 'lastCall', 'lastOutcome', 'lastAnswered', 'lastSnapshot', 'lastDoorOpen', 'lastDoorMethod') as $p) {
            addClassProperty(self::CLASS_NAME, $p);
        }
        $methods = array(
            'onRing' => '// doorbell pressed; $params["snapshot"] - visitor picture URL',
            'onAnswer' => '// call answered on the monitor',
            'onHangup' => '// answered call finished',
            'onMissed' => '// nobody answered; $params["snapshot"] - visitor picture URL',
            'onDoorOpen' => '// door unlocked; $params["method"] - Dahua method code, $params["how"] - text',
            'openDoor' => "// unlocks the door; \$params['channel'] - lock number, 1 or 2\n"
                . "include_once(DIR_MODULES . 'dahuavto/dahuavto.class.php');\n"
                . "\$dv = new dahuavto();\n"
                . "\$dv->loadConfig();\n"
                . "\$dv->openDoor(isset(\$params['channel']) ? \$params['channel'] : null);",
            'notifyTelegram' => "// service method of the dahuavto module: sends a Telegram message\n"
                . "include_once(DIR_MODULES . 'dahuavto/dahuavto.class.php');\n"
                . "\$dv = new dahuavto();\n"
                . "\$dv->loadConfig();\n"
                . "\$dv->telegramSend(isset(\$params['type']) ? \$params['type'] : '', isset(\$params['snapshot']) ? \$params['snapshot'] : '', isset(\$params['text']) ? \$params['text'] : '');"
        );
        foreach ($methods as $m => $code) {
            addClassMethod(self::CLASS_NAME, $m, $code);
        }
        addClassObject(self::CLASS_NAME, self::OBJECT_NAME);
    }

    function uninstall()
    {
        SQLExec('DROP TABLE IF EXISTS dahuavto_events');
        $files = glob($this->photoDir() . '*.jpg');
        if (is_array($files)) {
            foreach ($files as $f) {
                @unlink($f);
            }
        }
        @rmdir($this->photoDir());
        @unlink($this->diagFile());
        parent::uninstall();
    }

    function dbInstall($data)
    {
        $data = <<<EOD
 dahuavto_events: ID int(10) unsigned NOT NULL auto_increment
 dahuavto_events: ADDED datetime
 dahuavto_events: TYPE varchar(20) NOT NULL DEFAULT ''
 dahuavto_events: TITLE varchar(255) NOT NULL DEFAULT ''
 dahuavto_events: SNAPSHOT varchar(255) NOT NULL DEFAULT ''
EOD;
        parent::dbInstall($data);
    }
}
