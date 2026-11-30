<?php

/**
 * Hermetic tests for the retirement of the legacy bookingfrontend application WRITERS (task 50998; operator ruling
 * 2026-11-25 «Retire both»; GH issue 1567; forum/pe-tasks/50819 §1a/1b, validator 50884, pe-pm 50929 and 51000).
 *
 *   php tests/legacy-application-writers-retired/run.php
 *
 * `?menuaction=bookingfrontend.uiapplication.add` and `…add_contact` are served by the legacy booking_uiapplication,
 * which reads the «Deaktiver søknad» flag of a building at most and never of a resource. A GET to add_contact was
 * redirected to the Next client by StartPoint::execute(); a POST was not, and reached the handler; a GET to add was
 * not redirected either (it opened the legacy form: pe-pm 51021 ruled it redirected too, the form's submit being
 * retired). The same function (booking_uiapplication::add) serves the case officer as booking.uiapplication.add.
 *
 * A third writer is retired the same way: `…update_contact_informtation`, the submit handler of the legacy contact page
 * (operator rulings 2026-11-25 «Retire both» and «Also overwrite at checkout»; forum/pe-tasks/54160 A2; fact 54099). On a
 * POST it copies a client-sent customer_ssn onto every NEWPARTIAL1 line of the session and saves them
 * (booking/inc/class.uiapplication.inc.php, update_contact_informtation()); the Next client's checkout stamps the session's own.
 * A GET to it is NOT redirected (decision): it is a JSON endpoint whose only caller, the contact page's script, POSTs, and
 * a GET writes nothing (row S pins that every write sits behind its POST test).
 *
 * WHAT RUNS FOR REAL: StartPoint::execute() and StartPoint::run() (the two routes that dispatch a menuaction),
 * Sanitizer, phpgw::link, LegacyObjectHandler (CreateObject / include_class) and the real object factory, all from
 * HD_ROOT. EACH ROW RUNS IN ITS OWN PHP PROCESS: the GET redirect ends the request with exit, and the answer is read
 * from the headers and the spy log the process leaves at shutdown.
 * WHAT IS A STAND-IN: Settings, Sessions, Translation, Log, Config (they open the database), phpgwapi_common, and the two
 * handler classes. bookingfrontend_uiapplication and booking_uiapplication are SPIES that mirror the dispatch table
 * (public_functions) and, when their add() / add_contact() run, record the five writes the real handler makes
 * (bb_application, bb_application_resource, bb_application_date, a comment, the notification mail); the spy's
 * update_contact_informtation() records the one write fact 54099 reads (customer_ssn onto the session's lines), and only on a
 * POST, as the real handler writes only inside its POST branch (row S). «0 writes» here
 * therefore means «the routing never ran the handler»; it does not re-measure what the real handler writes (that is
 * for the live window), and the real class files are only read (row S). Rows C1/C2 are the control: they call the spy
 * directly, with no StartPoint, and show it records that write on a POST and none on a GET.
 *
 * Rows (a red-first run is: git archive b98c8c88a src | tar -x -C <dir> && HD_ROOT=<dir> php tests/…/run.php):
 *   P  the code under test is the HD_ROOT copy; the spies are the spies of this harness
 *   S  source: the real legacy class lists add, add_contact and update_contact_informtation in public_functions; StartPoint
 *      names exactly those three; the case officer's class does not list update_contact_informtation; the handler's
 *      writes sit behind its POST test (the first REQUEST_METHOD test, before the one bo->update())
 *   C  the control of the update_contact_informtation «0 writes» rows: the spy, called directly, records its write on a POST
 *      and none on a GET
 * FIX rows (fail on the base tree, pass on the fix):
 *   R1-R4   a POST to either menuaction, on either route (/bookingfrontend/ = execute, / = run): 303 to the Next
 *           client, the handler never constructed, 0 writes
 *   R5      the menuaction only in the POST body (the dispatcher takes GET first, then POST): retired too
 *   R6      PUT, PATCH, DELETE and a request with no method: retired (only GET and HEAD are read-only)
 *   R7      a fourth menuaction segment is ignored by the dispatcher, so it is retired too
 *   R8      a mixed-case spelling is retired too (a case-insensitive file system resolves the class file)
 *   R9      the POST answers the same Location as the GET it mirrors (add_contact, add), and the home page for no building
 *   R10     update_contact_informtation: the contact page's own request (a POST with phpgw_return_as=json and a customer_ssn
 *           in the body) on either route, the menuaction only in the POST body, PUT / PATCH / DELETE / no method, a fourth
 *           segment, a mixed-case spelling: 303 to the Next client checkout (the Location add_contact's GET redirect
 *           answers), the handler never constructed, 0 writes
 *   A1-A3   GET add (execute, not json): 303 to the building's page when it names a positive integer building_id (the
 *           links carry building_id; the copy links only application_id → home), junk values → home, handler never
 *           constructed
 * NO-BREAK rows (pass on the base tree AND on the fix):
 *   G   GET: add_contact still redirects to the checkout (execute); the Vipps return GET (payment_order_id) still reaches
 *       the handler; HEAD still reaches it; the generic route / still reaches the handler (it has no GET redirect for
 *       any page); the JSON GET of add (phpgw_return_as=json, the legacy forms' data feed) still reaches it; G6: the GET of
 *       update_contact_informtation is not redirected (the decision above), reaches the handler and writes nothing
 *   O   the case-officer add (booking.uiapplication.add, via /) POST still reaches its handler and writes (this is also
 *       the positive control of the write recorder); a bookingfrontend POST with the module spoofed in the menuaction
 *       (booking.uiapplication.add) is refused as it was, handler never constructed; O4: the same for
 *       booking.uiapplication.update_contact_informtation (the officer's class does not list it): the retirement is by the
 *       full bookingfrontend menuaction, the officer module is untouched
 *   X   another frontend's entry (/eventplannerfrontend/) still refuses a bookingfrontend menuaction: the retirement
 *       is scoped to the bookingfrontend entry (execute) and to the full menuaction (run)
 *   W   every OTHER bookingfrontend.uiapplication public function a POST can reach is unchanged (RECORD)
 *
 * Environment (optional): HD_ROOT = tree holding src/ (default: this repo). vendor/ comes from HD_ROOT if it has one,
 * else from this repo. PHP_BIN overrides the binary for the child processes. Exit code: 0 all pass, 1 any failure.
 */

namespace App\modules\phpgwapi\services {
    final class Settings
    {
        private static ?self $instance = null;
        private array $data = [];

        public static function getInstance(): self
        {
            return self::$instance ??= new self();
        }

        public function get($key = '')
        {
            return $this->data[$key] ?? null;
        }

        public function set($key, $value = null)
        {
            $this->data[$key] = $value;
            return $this;
        }

        public function update($key, $value)
        {
            $this->data[$key] = array_merge($this->data[$key] ?? [], (array)$value);
            return $this;
        }
    }

    final class Translation
    {
        private static ?self $instance = null;

        public static function getInstance(): self
        {
            return self::$instance ??= new self();
        }

        public function set_userlang($lang, $reset = false)
        {
        }
    }

    class Config
    {
        public function __construct($app = null)
        {
        }

        public function read()
        {
            return [];
        }
    }

    class Log
    {
        public function __call($name, $args)
        {
            \HW::$events[] = "log:{$name}";
        }
    }
}

namespace App\modules\phpgwapi\security {
    final class Sessions
    {
        private static ?self $instance = null;

        public static function getInstance(): self
        {
            return self::$instance ??= new self();
        }

        public function __call($name, $args)
        {
            return $name === 'get_session_id' ? 'harness-session' : ($name === '_get_session_vars' ? [] : null);
        }
    }
}

namespace {

    final class HW
    {
        public static array $events = [];   // «constructed:…», «handler:…»
        public static array $writes = [];   // what the spy handlers write
        public static array $warnings = [];

        public static function write(string $what): void
        {
            self::$writes[] = $what;
        }
    }

    if (!function_exists('lang')) {
        function lang($key = '', ...$args)
        {
            return $key;
        }
    }

    // The tree the child's include_class() reads: spies for the two handler classes, and stand-ins for the classes the real code imports.
    const HW_WRITES = ['bb_application', 'bb_application_resource', 'bb_application_date', 'bb_application_comment', 'mail:send_notification'];
    // update_contact_informtation(): customer_ssn onto every NEWPARTIAL1 line of the session, then bo->update() (fact 54099)
    const HW_WRITES_SSN = ['bb_application.customer_ssn'];
    const HW_WRITERS = ['add' => HW_WRITES, 'add_contact' => HW_WRITES, 'update_contact_informtation' => HW_WRITES_SSN];
    // the real handler writes only inside `if ($_SERVER['REQUEST_METHOD'] == 'POST')`: so does its spy
    const HW_POST_ONLY_WRITERS = ['update_contact_informtation'];
    const HW_BF_FUNCTIONS = ['add', 'add_contact', 'confirm', 'delete_partial', 'edit', 'show', 'get_activity_data', 'get_partials', 'set_block', 'cancel_block', 'update_contact_informtation', 'check_collision_for_deny_resources'];

    function hw_spy_source(string $class, array $functions, string $label): string
    {
        $table = var_export(array_fill_keys($functions, true), true);
        $writers = var_export(HW_WRITERS, true);
        $postOnly = var_export(HW_POST_ONLY_WRITERS, true);
        return <<<PHP
<?php
class {$class}
{
	public \$public_functions = {$table};

	public function __construct()
	{
		HW::\$events[] = 'constructed:{$label}';
	}

	public function __call(\$name, \$args)
	{
		HW::\$events[] = 'handler:{$label}.' . \$name;
		\$writers = {$writers};
		if (isset(\$writers[\$name]) && (!in_array(\$name, {$postOnly}, true) || (\$_SERVER['REQUEST_METHOD'] ?? '') === 'POST')) {
			foreach (\$writers[\$name] as \$table) {
				HW::write(\$table);
			}
		}
	}
}

PHP;
    }

    function hw_build_tree(string $dir, string $root): void
    {
        $files = [
            'bookingfrontend/inc/class.uiapplication.inc.php' => hw_spy_source('bookingfrontend_uiapplication', HW_BF_FUNCTIONS, 'bookingfrontend.uiapplication'),
            'booking/inc/class.uiapplication.inc.php'         => hw_spy_source('booking_uiapplication', ['add', 'index', 'show', 'edit'], 'booking.uiapplication'),
            // the three classes class.xslttemplates.inc.php imports when LegacyObjectHandler loads it
            'phpgwapi/inc/class.browser.inc.php'              => "<?php\nclass phpgwapi_browser\n{\n}\n",
            'phpgwapi/inc/class.xmlhelper.inc.php'            => "<?php\nclass phpgwapi_xmlhelper\n{\n}\n",
            // the legacy common class: header/footer are no-ops, exit ends the process like the real one
            'phpgwapi/inc/class.common.inc.php'               => "<?php\nclass phpgwapi_common\n{\n\tpublic function phpgw_header(\$noframe = false)\n\t{\n\t}\n\n\tpublic function phpgw_footer()\n\t{\n\t}\n\n\tpublic function phpgw_final()\n\t{\n\t}\n\n\tpublic function phpgw_exit(\$exit = false)\n\t{\n\t\texit;\n\t}\n}\n",
        ];
        foreach ($files as $path => $source) {
            @mkdir(dirname($dir . '/' . $path), 0777, true);
            file_put_contents($dir . '/' . $path, $source);
        }
        // the REAL object factory of phpgwapi (CreateObject('phpgwapi.config') goes through it). A symlink: require_once
        // resolves it to the file LegacyObjectHandler already included, so the class is not declared twice.
        symlink($root . '/src/modules/phpgwapi/inc/class.ofphpgwapi.inc.php', $dir . '/phpgwapi/inc/class.ofphpgwapi.inc.php');
    }

    // ===================================================================================== CHILD: one request
    function hw_child(): void
    {
        $row = json_decode((string)getenv('HW_ROW'), true);
        $root = (string)getenv('HD_ROOT');
        $repo = dirname(__DIR__, 2);
        $tmp = (string)getenv('HW_TREE');

        define('SRC_ROOT_PATH', $root . '/src');
        define('PHPGW_SERVER_ROOT', $tmp);
        error_reporting(E_ALL);
        set_error_handler(static function (int $no, string $message, string $file = '', int $line = 0): bool {
            if (!($no & (E_DEPRECATED | E_USER_DEPRECATED))) {
                HW::$warnings[] = $message . ' @' . basename($file) . ':' . $line;
            }
            return true;
        });

        // composer for slim/psr7, then App\ from HD_ROOT registered in front of it
        require (is_file($root . '/vendor/autoload.php') ? $root : $repo) . '/vendor/autoload.php';
        spl_autoload_register(static function (string $class) use ($root): void {
            if (str_starts_with($class, 'App\\')) {
                $file = $root . '/src/' . str_replace('\\', '/', substr($class, 4)) . '.php';
                if (is_file($file)) {
                    require $file;
                }
            }
        }, true, true);
        require_once SRC_ROOT_PATH . '/helpers/Sanitizer.php';
        include_once SRC_ROOT_PATH . '/helpers/phpgw.php';

        $_SERVER['HTTPS'] = 'on';
        $_SERVER['SERVER_PORT'] = '443';
        $_SERVER['HTTP_HOST'] = 'pe-api.test';
        if ($row['verb'] === '') {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $row['verb'];
        }
        $_GET = $row['get'];
        $_POST = $row['post'];
        $_REQUEST = array_merge($_GET, $_POST);
        $_COOKIE = [];

        $settings = \App\modules\phpgwapi\services\Settings::getInstance();
        $settings->set('server', ['webserver_url' => '/', 'hostname' => 'pe-api.test', 'enforce_ssl' => true, 'usecookies' => true]);
        $settings->set('flags', ['currentapp' => str_starts_with($row['entry'], 'execute') ? (explode(':', $row['entry'])[1] ?? 'bookingfrontend') : (explode('.', (string)($_GET['menuaction'] ?? $_POST['menuaction'] ?? ''))[0] ?: 'home')]);
        $settings->set('user', ['domain' => 'default', 'preferences' => ['common' => ['lang' => 'no', 'template_set' => 'bookingfrontend_2']]]);

        $result = ['completed' => false, 'status' => null, 'location' => null, 'headers' => [], 'output' => '', 'fatal' => null];
        ob_start();
        register_shutdown_function(static function () use (&$result): void {
            $result['output'] = (string)ob_get_clean();
            $result['headers'] = function_exists('xdebug_get_headers') ? xdebug_get_headers() : headers_list();
            $result['http_code'] = http_response_code();
            $last = error_get_last();
            if ($last && in_array($last['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
                $result['fatal'] = $last['message'];
            }
            $result['events'] = HW::$events;
            $result['writes'] = HW::$writes;
            $result['warnings'] = array_values(array_unique(HW::$warnings));
            fwrite(STDOUT, "\nHW_RESULT:" . json_encode($result) . "\n");
        });

        // the instrument: does this PHP record header() calls? (the CLI does not; Xdebug in develop mode does)
        header('X-Hw-Probe: 1');
        $result['header_probe'] = in_array('X-Hw-Probe: 1', function_exists('xdebug_get_headers') ? xdebug_get_headers() : headers_list(), true);

        if (str_starts_with($row['entry'], 'direct:')) {
            // the control: the spy handler called directly, with no StartPoint in front of it
            require_once $tmp . '/bookingfrontend/inc/class.uiapplication.inc.php';
            $function = substr($row['entry'], 7);
            (new \bookingfrontend_uiapplication())->{$function}();
            $result['completed'] = true;
            return;
        }

        $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest($row['verb'] === '' ? 'POST' : $row['verb'], 'https://pe-api.test/bookingfrontend/');
        $response = new \Slim\Psr7\Response();
        $startPoint = new \App\modules\phpgwapi\controllers\StartPoint();
        $answer = str_starts_with($row['entry'], 'execute')
            ? $startPoint->execute($request, $response, explode(':', $row['entry'])[1] ?? 'bookingfrontend')
            : $startPoint->run($request, $response);

        $result['completed'] = true;
        $result['status'] = $answer->getStatusCode();
        $result['location'] = $answer->getHeaderLine('Location') ?: null;
        $result['body'] = (string)$answer->getBody();
    }

    /** Which file StartPoint loads from, and what it declares: the provenance row. */
    function hw_probe(): void
    {
        $root = (string)getenv('HD_ROOT');
        require (is_file($root . '/vendor/autoload.php') ? $root : dirname(__DIR__, 2)) . '/vendor/autoload.php';
        spl_autoload_register(static function (string $class) use ($root): void {
            if (str_starts_with($class, 'App\\')) {
                $file = $root . '/src/' . str_replace('\\', '/', substr($class, 4)) . '.php';
                if (is_file($file)) {
                    require $file;
                }
            }
        }, true, true);
        $reflection = new \ReflectionClass(\App\modules\phpgwapi\controllers\StartPoint::class);
        echo json_encode(['startpoint' => $reflection->getFileName(), 'consts' => $reflection->getConstants()]);
    }

    if (($argv[1] ?? '') === '--child') {
        hw_child();
        exit(0);
    }
    if (($argv[1] ?? '') === '--probe') {
        hw_probe();
        exit(0);
    }

    // ===================================================================================== PARENT: the rows
    $root = getenv('HD_ROOT') ?: dirname(__DIR__, 2);
    $repo = dirname(__DIR__, 2);
    $php = getenv('PHP_BIN') ?: PHP_BINARY;
    $tree = sys_get_temp_dir() . '/hw-legacy-writers-' . getmypid();
    hw_build_tree($tree, $root);
    register_shutdown_function(static function () use ($tree): void {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tree, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($tree);
    });

    $failures = [];
    $passed = 0;
    $check = static function (string $name, bool $ok, string $detail = '') use (&$failures, &$passed): void {
        if ($ok) {
            $passed++;
        } else {
            $failures[] = $name . ($detail !== '' ? " — {$detail}" : '');
        }
    };

    /** One request in its own process. @return array the child's result, or ['crashed' => stderr] */
    $request = static function (string $entry, string $verb, array $get = [], array $post = []) use ($php, $root, $tree): array {
        $env = array_merge(getenv(), ['HW_ROW' => json_encode(['entry' => $entry, 'verb' => $verb, 'get' => $get, 'post' => $post]), 'HD_ROOT' => $root, 'HW_TREE' => $tree]);
        $proc = proc_open([$php, __FILE__, '--child'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        proc_close($proc);
        if (!preg_match('/HW_RESULT:(.*)$/m', $out, $m)) {
            return ['crashed' => trim($err . ' ' . $out)];
        }
        $result = json_decode($m[1], true);
        $result['stderr'] = trim($err);
        return $result;
    };
    $locationHeader = static function (array $r): ?string {
        foreach ($r['headers'] ?? [] as $h) {
            if (stripos($h, 'Location:') === 0) {
                return trim(substr($h, 9));
            }
        }
        return $r['location'] ?? null;
    };
    $reached = static fn(array $r, string $label): bool => in_array("handler:{$label}", $r['events'] ?? [], true);
    $constructed = static fn(array $r): array => array_values(array_filter($r['events'] ?? [], static fn($e) => str_starts_with($e, 'constructed:')));
    $describe = static fn(array $r): string => isset($r['crashed']) ? 'CRASH ' . substr($r['crashed'], 0, 300) : json_encode(['completed' => $r['completed'], 'status' => $r['status'], 'http' => $r['http_code'] ?? null, 'location' => $r['location'], 'headers' => $r['headers'], 'events' => $r['events'], 'writes' => count($r['writes']), 'fatal' => $r['fatal'], 'warnings' => $r['warnings']]);

    $BF_ADD = ['menuaction' => 'bookingfrontend.uiapplication.add', 'building_id' => '10', 'resource_id' => '952'];
    $BF_CONTACT = ['menuaction' => 'bookingfrontend.uiapplication.add_contact'];

    /** The retirement: a 303 with a Location, nothing constructed, nothing written. */
    $retired = static function (string $name, array $r, ?string $location = null) use ($check, $constructed, $describe, $locationHeader): void {
        if (isset($r['crashed'])) {
            $check($name, false, $describe($r));
            return;
        }
        $check("{$name}: answers 303", $r['status'] === 303, $describe($r));
        $check("{$name}: has a Location", ($r['location'] ?? '') !== '', $describe($r));
        if ($location !== null) {
            $check("{$name}: Location is {$location}", ($r['location'] ?? null) === $location, $describe($r));
        }
        $check("{$name}: the handler class is never constructed", $constructed($r) === [], $describe($r));
        $check("{$name}: 0 writes", $r['writes'] === [], $describe($r));
        $check("{$name}: no fatal", $r['fatal'] === null, $describe($r));
    };

    // --- P: the code under test is the HD_ROOT copy
    $p = $request('execute', 'GET', []);
    $check('P the harness ran', !isset($p['crashed']), $describe($p));
    $check('P the instrument records header() calls (the exit-based GET redirect is read from them; needs Xdebug in develop mode on the CLI)', ($p['header_probe'] ?? false) === true, $describe($p));
    $probe = static function () use ($root, $php): array {
        $proc = proc_open([$php, __FILE__, '--probe'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_merge(getenv(), ['HD_ROOT' => $root]));
        $out = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($proc);
        return json_decode($out, true) ?: [];
    };
    $probed = $probe();
    $want = realpath($root . '/src') . '/';
    $check('P StartPoint loads from HD_ROOT', isset($probed['startpoint']) && str_starts_with((string)realpath($probed['startpoint']), $want), json_encode($probed));

    // --- S: source
    $legacySource = (string)@file_get_contents($root . '/src/modules/bookingfrontend/inc/class.uiapplication.inc.php');
    foreach (['add', 'add_contact', 'update_contact_informtation'] as $fn) {
        $check("S real bookingfrontend_uiapplication lists {$fn} in public_functions", (bool)preg_match("/'{$fn}'\\s*=>\\s*true/", $legacySource));
    }
    $retiredNames = (array)($probed['consts']['RETIRED_LEGACY_WRITERS'] ?? []);
    sort($retiredNames);
    $check('S StartPoint retires exactly bookingfrontend.uiapplication.add, .add_contact and .update_contact_informtation (FIX row)',
        $retiredNames === ['bookingfrontend.uiapplication.add', 'bookingfrontend.uiapplication.add_contact', 'bookingfrontend.uiapplication.update_contact_informtation'], json_encode($retiredNames));
    // the facts the spy of update_contact_informtation models (fact 54099): the writes of the real handler sit behind its POST test
    $officerSource = (string)@file_get_contents($root . '/src/modules/booking/inc/class.uiapplication.inc.php');
    $uciFrom = strpos($officerSource, 'function update_contact_informtation');
    $uciTo = $uciFrom === false ? false : strpos($officerSource, 'function add_contact', $uciFrom);
    $uciSource = ($uciFrom !== false && $uciTo !== false) ? substr($officerSource, $uciFrom, $uciTo - $uciFrom) : '';
    $uciPost = strpos($uciSource, "REQUEST_METHOD'] == 'POST'");
    $uciUpdate = strpos($uciSource, '$this->bo->update($application)');
    $check('S the real update_contact_informtation: its first REQUEST_METHOD test is the POST one, it comes before the one bo->update() of the handler (a GET writes nothing)',
        $uciPost !== false && $uciPost === strpos($uciSource, 'REQUEST_METHOD') && $uciUpdate !== false && $uciPost < $uciUpdate && substr_count($uciSource, '$this->bo->update(') === 1,
        json_encode(['function_found' => $uciSource !== '', 'post_test_at' => $uciPost, 'first_method_test_at' => strpos($uciSource, 'REQUEST_METHOD'), 'bo_update_at' => $uciUpdate]));
    $check('S the real update_contact_informtation copies a customer_ssn from the POST body onto the session\'s lines (the copied field list and the POST fallback)',
        str_contains($uciSource, "'customer_ssn',") && str_contains($uciSource, "Sanitizer::get_var('customer_ssn', 'string', 'POST')"), '');
    $check('S the case officer\'s class (booking_uiapplication) does not list update_contact_informtation in public_functions (the officer module is not reached by name)',
        $officerSource !== '' && !preg_match("/'update_contact_informtation'\\s*=>\\s*true/", $officerSource), '');

    // --- G: GET unchanged (NO-BREAK)
    $gHome = $request('execute', 'GET', []);
    $gContact = $request('execute', 'GET', $BF_CONTACT);
    $homeLocation = $locationHeader($gHome);
    $checkoutLocation = $locationHeader($gContact);
    $check('G0 GET without a menuaction redirects to the Next client home (the control for the add POST target)', $homeLocation !== null && str_ends_with((string)preg_replace('/\?$/', '', $homeLocation), '/bookingfrontend/client/'), $describe($gHome));
    $check('G1 GET add_contact redirects to the Next client checkout (the instrument sees the redirect)', $checkoutLocation !== null && str_ends_with((string)preg_replace('/\?$/', '', $checkoutLocation), '/bookingfrontend/client/checkout'), $describe($gContact));
    $check('G1 GET add_contact: the request ended in a redirect (302) and the handler was not constructed', ($gContact['http_code'] ?? 0) === 302 && $constructed($gContact) === [], $describe($gContact));
    $gAdd = $request('execute', 'GET', $BF_ADD);
    $addLocation = $locationHeader($gAdd);
    $gVipps = $request('execute', 'GET', $BF_CONTACT + ['payment_order_id' => 'abc']);
    $check('G3 the legacy Vipps return (GET add_contact + payment_order_id) still reaches the handler', $reached($gVipps, 'bookingfrontend.uiapplication.add_contact') && $locationHeader($gVipps) === null, $describe($gVipps));
    $gHead = $request('execute', 'HEAD', $BF_ADD);
    $check('G4 HEAD add still reaches the handler', $reached($gHead, 'bookingfrontend.uiapplication.add'), $describe($gHead));
    $gRun = $request('run', 'GET', $BF_CONTACT);
    $check('G5 GET add_contact through the generic route / still reaches the handler (no GET redirect lives in run())', $reached($gRun, 'bookingfrontend.uiapplication.add_contact'), $describe($gRun));
    // G6: the GET decision for update_contact_informtation: not redirected (a JSON endpoint whose only caller POSTs), and it writes nothing
    $BF_UCI = ['menuaction' => 'bookingfrontend.uiapplication.update_contact_informtation'];
    foreach (['execute' => 'execute', 'run' => 'run'] as $label => $entry) {
        $gUci = $request($entry, 'GET', $BF_UCI + ['phpgw_return_as' => 'json']);
        $check("G6 GET update_contact_informtation ({$label}) is not redirected: it reaches the handler, no 303, no Location, 0 writes",
            $reached($gUci, 'bookingfrontend.uiapplication.update_contact_informtation') && ($gUci['status'] ?? null) !== 303 && $locationHeader($gUci) === null && ($gUci['writes'] ?? null) === [], $describe($gUci));
    }

    // --- A: GET add is redirected too, to the building when the link names one (FIX rows; pe-pm 51021)
    $check('A1 GET add with building_id=10: 303 to the Next client page of building 10, handler never constructed, 0 writes',
        !isset($gAdd['crashed']) && $gAdd['status'] === 303 && is_string($addLocation) && str_ends_with((string)preg_replace('/\?$/', '', $addLocation), '/bookingfrontend/client/building/10')
        && $constructed($gAdd) === [] && $gAdd['writes'] === [], $describe($gAdd));
    $gCopy = $request('execute', 'GET', ['menuaction' => 'bookingfrontend.uiapplication.add', 'application_id' => '77']);
    $check('A2 GET add by application_id only (the copy links): 303 to the Next home page', ($gCopy['status'] ?? null) === 303 && ($gCopy['location'] ?? null) === $homeLocation && $constructed($gCopy) === [], $describe($gCopy));
    foreach (['abc', '0', '-5', '1.5', '10 OR 1', '010', '99999999999999999999', ''] as $junk) {
        $gJunk = $request('execute', 'GET', ['menuaction' => 'bookingfrontend.uiapplication.add', 'building_id' => $junk]);
        $check('A3 GET add with building_id=' . var_export($junk, true) . ': 303 to the Next home page, nothing from the value in the Location', ($gJunk['status'] ?? null) === 303 && ($gJunk['location'] ?? null) === $homeLocation, $describe($gJunk));
    }
    $gArray = $request('execute', 'GET', ['menuaction' => 'bookingfrontend.uiapplication.add', 'building_id' => ['10']]);
    $check('A3 GET add with building_id[]=10 (an array): 303 to the Next home page', ($gArray['status'] ?? null) === 303 && ($gArray['location'] ?? null) === $homeLocation, $describe($gArray));
    $gAddJson = $request('execute', 'GET', $BF_ADD + ['phpgw_return_as' => 'json']);
    $check('G2 the JSON GET of add (the legacy forms\' data feed) still reaches the handler, no redirect', $reached($gAddJson, 'bookingfrontend.uiapplication.add') && $locationHeader($gAddJson) === null, $describe($gAddJson));
    $gAddRun = $request('run', 'GET', $BF_ADD);
    $check('G2b GET add through the generic route / still reaches the handler (run() has no GET redirect for any page: RECORD)', $reached($gAddRun, 'bookingfrontend.uiapplication.add') && $locationHeader($gAddRun) === null, $describe($gAddRun));

    // --- R: the retirement (FIX rows)
    $retired('R1 execute POST add', $request('execute', 'POST', $BF_ADD), $addLocation);
    $retired('R2 execute POST add_contact', $request('execute', 'POST', $BF_CONTACT), $checkoutLocation);
    $retired('R3 run POST add', $request('run', 'POST', $BF_ADD), $addLocation);
    $retired('R4 run POST add_contact', $request('run', 'POST', $BF_CONTACT), $checkoutLocation);
    $retired('R5a execute POST add_contact, menuaction in the POST body only', $request('execute', 'POST', [], $BF_CONTACT), $checkoutLocation);
    $retired('R5b run POST add, menuaction and building_id in the POST body only', $request('run', 'POST', [], $BF_ADD), $addLocation);
    foreach (['PUT', 'PATCH', 'DELETE', ''] as $verb) {
        $retired('R6 execute ' . ($verb === '' ? '(no method)' : $verb) . ' add_contact', $request('execute', $verb, $BF_CONTACT), $checkoutLocation);
    }
    $retired('R6 run PUT add', $request('run', 'PUT', $BF_ADD), $addLocation);
    $retired('R7 execute POST add_contact.extra (fourth segment)', $request('execute', 'POST', ['menuaction' => 'bookingfrontend.uiapplication.add_contact.extra']), $checkoutLocation);
    $retired('R7 run POST add.extra (fourth segment)', $request('run', 'POST', ['menuaction' => 'bookingfrontend.uiapplication.add.extra']), $homeLocation);
    $retired('R8 run POST BookingFrontend.UiApplication.ADD_CONTACT (mixed case)', $request('run', 'POST', ['menuaction' => 'BookingFrontend.UiApplication.ADD_CONTACT']), $checkoutLocation);
    $retired('R8 run POST bookingfrontend.uiapplication.ADD (mixed case)', $request('run', 'POST', ['menuaction' => 'bookingfrontend.uiapplication.ADD']), $homeLocation);
    // R9: «answers like the GET» — the POST and the GET carry the same Location, byte for byte
    $postContact = $request('execute', 'POST', $BF_CONTACT);
    $check('R9 POST add_contact Location equals the GET add_contact Location byte for byte', $checkoutLocation !== null && ($postContact['location'] ?? null) === $checkoutLocation, ($postContact['location'] ?? 'none') . ' vs ' . ($checkoutLocation ?? 'none'));
    $postAdd = $request('execute', 'POST', $BF_ADD);
    $check('R9 POST add Location equals the GET add Location byte for byte', $addLocation !== null && ($postAdd['location'] ?? null) === $addLocation, ($postAdd['location'] ?? 'none') . ' vs ' . ($addLocation ?? 'none'));
    $postAddNoBuilding = $request('execute', 'POST', ['menuaction' => 'bookingfrontend.uiapplication.add']);
    $check('R9 POST add without a building_id: the Next home page, byte for byte as the no-menuaction GET redirect', $homeLocation !== null && ($postAddNoBuilding['location'] ?? null) === $homeLocation, ($postAddNoBuilding['location'] ?? 'none') . ' vs ' . ($homeLocation ?? 'none'));

    // --- R10: update_contact_informtation, the legacy contact page's submit handler (FIX rows; forum/pe-tasks/54160 A2, fact 54099)
    $UCI_JSON = $BF_UCI + ['phpgw_return_as' => 'json'];
    $UCI_BODY = ['customer_ssn' => '12345678901', 'contact_name' => 'harness', 'contact_email' => 'harness@example.invalid', 'contact_email2' => 'harness@example.invalid'];
    $retired('R10 execute POST update_contact_informtation, the contact page\'s own request (phpgw_return_as=json, a customer_ssn in the body)', $request('execute', 'POST', $UCI_JSON, $UCI_BODY), $checkoutLocation);
    $retired('R10 run POST update_contact_informtation, the same request', $request('run', 'POST', $UCI_JSON, $UCI_BODY), $checkoutLocation);
    $retired('R10 execute POST update_contact_informtation, the menuaction only in the POST body', $request('execute', 'POST', [], $BF_UCI + $UCI_BODY), $checkoutLocation);
    foreach (['PUT', 'PATCH', 'DELETE', ''] as $verb) {
        $retired('R10 execute ' . ($verb === '' ? '(no method)' : $verb) . ' update_contact_informtation', $request('execute', $verb, $UCI_JSON, $UCI_BODY), $checkoutLocation);
    }
    $retired('R10 execute POST update_contact_informtation.extra (fourth segment)', $request('execute', 'POST', ['menuaction' => 'bookingfrontend.uiapplication.update_contact_informtation.extra'], $UCI_BODY), $checkoutLocation);
    $retired('R10 run POST BookingFrontend.UiApplication.UPDATE_CONTACT_INFORMTATION (mixed case)', $request('run', 'POST', ['menuaction' => 'BookingFrontend.UiApplication.UPDATE_CONTACT_INFORMTATION'], $UCI_BODY), $checkoutLocation);

    // --- O: the case-officer add and the spoof (NO-BREAK)
    $officer = $request('run', 'POST', ['menuaction' => 'booking.uiapplication.add', 'building_id' => '10']);
    $check('O1 officer POST booking.uiapplication.add (via /) reaches its handler', $reached($officer, 'booking.uiapplication.add') && $officer['status'] === 200, $describe($officer));
    $check('O1 and it writes: the write recorder sees the five writes (the positive control of every «0 writes» row)', count($officer['writes'] ?? []) === count(HW_WRITES), $describe($officer));
    $officerBody = $request('run', 'POST', [], ['menuaction' => 'booking.uiapplication.add']);
    $check('O2 officer POST with the menuaction in the body only still reaches its handler', $reached($officerBody, 'booking.uiapplication.add'), $describe($officerBody));
    $spoof = $request('execute', 'POST', ['menuaction' => 'booking.uiapplication.add', 'building_id' => '10']);
    $check('O3 a bookingfrontend POST naming booking.uiapplication.add is refused: handler never constructed, 0 writes', !isset($spoof['crashed']) && $constructed($spoof) === [] && $spoof['writes'] === [], $describe($spoof));
    $check('O3 and the refusal is the existing «Access not permitted» page, not a redirect', str_contains((string)($spoof['output'] ?? ''), 'Access not permitted') && $locationHeader($spoof) === null, $describe($spoof) . ' output=' . substr((string)($spoof['output'] ?? ''), 0, 120));

    $spoofUci = $request('execute', 'POST', ['menuaction' => 'booking.uiapplication.update_contact_informtation'], $UCI_BODY);
    $check('O4 a bookingfrontend POST naming booking.uiapplication.update_contact_informtation is refused as it was: the «Access not permitted» page, no 303, handler never constructed, 0 writes (the retirement is by the full bookingfrontend menuaction)',
        !isset($spoofUci['crashed']) && ($spoofUci['status'] ?? null) !== 303 && $locationHeader($spoofUci) === null && $constructed($spoofUci) === [] && ($spoofUci['writes'] ?? null) === []
        && str_contains((string)($spoofUci['output'] ?? ''), 'Access not permitted'), $describe($spoofUci) . ' output=' . substr((string)($spoofUci['output'] ?? ''), 0, 120));
    $officerUci = $request('run', 'POST', ['menuaction' => 'booking.uiapplication.update_contact_informtation'], $UCI_BODY);
    $check('O4 and through the generic route /: not retired (no 303, no Location) and not run either: the officer\'s class does not list it, so no handler event and 0 writes',
        !isset($officerUci['crashed']) && ($officerUci['status'] ?? null) !== 303 && $locationHeader($officerUci) === null
        && !in_array('handler:booking.uiapplication.update_contact_informtation', $officerUci['events'] ?? [], true) && ($officerUci['writes'] ?? null) === [], $describe($officerUci));

    // --- X: the other frontends' entries are not touched: they refuse a bookingfrontend menuaction as they did (NO-BREAK)
    $foreign = $request('execute:eventplannerfrontend', 'POST', $BF_CONTACT);
    $check('X POST bookingfrontend.uiapplication.add_contact through /eventplannerfrontend/ is still the «Access not permitted» page: no 303, handler never constructed',
        !isset($foreign['crashed']) && $foreign['status'] !== 303 && $locationHeader($foreign) === null && $constructed($foreign) === [] && str_contains((string)($foreign['output'] ?? ''), 'Access not permitted'), $describe($foreign));

    // --- C: the control of the update_contact_informtation «0 writes» rows: the spy, called directly with no StartPoint in front of it
    $directPost = $request('direct:update_contact_informtation', 'POST', [], $UCI_BODY);
    $check('C1 the spy of update_contact_informtation records its write on a POST (the recorder can see this handler\'s write, so a «0 writes» row is a refusal)',
        !isset($directPost['crashed']) && ($directPost['writes'] ?? null) === HW_WRITES_SSN && $reached($directPost, 'bookingfrontend.uiapplication.update_contact_informtation'), $describe($directPost));
    $directGet = $request('direct:update_contact_informtation', 'GET', $UCI_JSON);
    $check('C2 ... and records none on a GET (the real handler writes only inside its POST branch: row S)',
        !isset($directGet['crashed']) && ($directGet['writes'] ?? null) === [] && $reached($directGet, 'bookingfrontend.uiapplication.update_contact_informtation'), $describe($directGet));

    // --- W: every other legacy applicant function a POST can reach is unchanged (RECORD); update_contact_informtation left this list: it is retired (R10)
    foreach (['confirm', 'delete_partial', 'edit', 'show', 'set_block', 'cancel_block', 'check_collision_for_deny_resources', 'get_partials'] as $fn) {
        $w = $request('execute', 'POST', ['menuaction' => "bookingfrontend.uiapplication.{$fn}"]);
        $check("W POST bookingfrontend.uiapplication.{$fn} still reaches its handler (not retired here)", $reached($w, "bookingfrontend.uiapplication.{$fn}"), $describe($w));
    }

    // ---------------------------------------------------------------------------------------------------
    if (getenv('HW_VERBOSE')) {
        $show = static fn(string $label, array $r) => printf("%-34s status=%s http=%s location=%s constructed=%d writes=%d\n", $label, var_export($r['status'] ?? null, true), var_export($r['http_code'] ?? null, true), $r['location'] ?? ($r['headers'][1] ?? $r['headers'][0] ?? '-'), count($constructed($r)), count($r['writes'] ?? []));
        $show('GET  add_contact (execute)', $gContact);
        $show('GET  add (execute)', $gAdd);
        $show('GET  add, application_id only', $gCopy);
        $show('GET  add, json (execute)', $gAddJson);
        $show('GET  add via / (run)', $gAddRun);
        $show('POST add (execute)', $postAdd);
        $show('POST add_contact (execute)', $postContact);
        $show('POST add via / (run)', $request('run', 'POST', $BF_ADD));
        $show('POST officer booking.add via /', $officer);
        $show('POST spoof booking.add (bf entry)', $spoof);
    }
    foreach ($failures as $f) {
        echo "FAIL  {$f}\n";
    }
    echo ($failures ? 'RED' : 'GREEN') . "  {$passed} passed, " . count($failures) . " failed (HD_ROOT={$root})\n";
    exit($failures ? 1 : 0);
}
