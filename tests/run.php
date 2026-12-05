<?php
/**
 * Dependency-free test runner for the PHP SDK. Runs the language-neutral conformance cases
 * (sdk/conformance/cases.json) against a mock Davix H2I server -- the same cases the Node SDK runs,
 * so both SDKs send identical requests and map errors identically.
 *
 *   php tests/run.php
 */
require __DIR__ . '/../autoload.php';

use Davix\H2I\Client;
use Davix\H2I\Exceptions as E;

$GLOBALS['passed'] = 0;
$GLOBALS['failed'] = 0;
$GLOBALS['failures'] = [];

function ok($cond, $msg)
{
    if (!$cond) {
        throw new \RuntimeException('assertion failed: ' . $msg);
    }
}
function norm($v)
{
    if (is_array($v)) {
        $isList = $v === [] || array_keys($v) === range(0, count($v) - 1);
        if (!$isList) {
            ksort($v);
        }
        return array_map('norm', $v);
    }
    return $v;
}
function eq($actual, $expected, $msg = '')
{
    if (json_encode(norm($actual)) !== json_encode(norm($expected))) {
        throw new \RuntimeException("expected " . json_encode($expected) . " got " . json_encode($actual) . ($msg ? " ($msg)" : ''));
    }
}
function test($name, callable $fn)
{
    try {
        $fn();
        $GLOBALS['passed']++;
        echo "ok   - $name\n";
    } catch (\Throwable $e) {
        $GLOBALS['failed']++;
        $GLOBALS['failures'][] = $name . ': ' . $e->getMessage();
        echo "FAIL - $name\n       " . $e->getMessage() . "\n";
    }
}

// ---- mock server ---------------------------------------------------------------------------
// H2I_MOCK_URL: a mock server that is already running (a PHP container has no Node.js to start one)
$base = getenv('H2I_MOCK_URL');
if (!$base) {
    $mockPath = realpath(__DIR__ . '/../../conformance/mock-server.js');
    $proc = proc_open(['node', $mockPath], [1 => ['pipe', 'w'], 2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']], $pipes);
    if (!is_resource($proc)) {
        fwrite(STDERR, "cannot start the mock server (node is required)\n");
        exit(2);
    }
    $line = fgets($pipes[1]);
    if (!preg_match('/PORT=(\d+)/', (string) $line, $m)) {
        fwrite(STDERR, "mock server did not start\n");
        exit(2);
    }
    $base = 'http://127.0.0.1:' . $m[1];
    register_shutdown_function(function () use ($proc) {
        proc_terminate($proc);
    });
}

function ctl($path, $body = null)
{
    global $base;
    $opts = ['http' => ['method' => $body === null ? 'GET' : 'POST', 'header' => "Content-Type: application/json\r\n", 'content' => $body === null ? '' : json_encode($body), 'ignore_errors' => true, 'timeout' => 10]];
    return json_decode(file_get_contents($base . $path, false, stream_context_create($opts)), true);
}
function resetMock()
{
    ctl('/__mock/reset', []);
}
function requests()
{
    return ctl('/__mock/requests');
}
function client(array $extra = [])
{
    global $base, $CASES;
    return new Client(array_merge(['apiKey' => $CASES['apiKey'], 'baseUrl' => $base, 'sleeper' => function ($ms) {
    }], $extra));
}
function hydrate($v)
{
    if (is_array($v)) {
        if (isset($v['$file'])) {
            $f = $v['$file'];
            $out = ['data' => $f['content'], 'filename' => $f['filename']];
            if (isset($f['contentType'])) {
                $out['contentType'] = $f['contentType'];
            }
            return $out;
        }
        $o = [];
        foreach ($v as $k => $x) {
            $o[$k] = hydrate($x);
        }
        return $o;
    }
    return $v;
}
function kindOf(\Throwable $e)
{
    $map = [
        E\TimeoutException::class => 'timeout', E\NetworkException::class => 'network', E\ConfigException::class => 'config',
        E\RateLimitException::class => 'rate_limit', E\ValidationException::class => 'validation', E\UploadException::class => 'upload',
        E\AuthenticationException::class => 'auth', E\PlanException::class => 'plan', E\QuotaException::class => 'quota',
        E\ProcessingException::class => 'processing', E\ConflictException::class => 'conflict', E\NotFoundException::class => 'not_found',
        E\JobException::class => 'job', E\ServerException::class => 'server', E\AiException::class => 'ai', E\KeyException::class => 'key',
        E\SignedUrlException::class => 'signed_url', E\ApiException::class => 'api',
    ];
    foreach ($map as $cls => $kind) {
        if ($e instanceof $cls) {
            return $kind;
        }
    }
    return 'other';
}
function assertWire($rec, $expect, $apiKey)
{
    eq($rec['method'], $expect['method']);
    eq($rec['path'], $expect['path']);
    if (isset($expect['query'])) {
        eq($rec['query'], $expect['query']);
    }
    if (isset($expect['contentType'])) {
        eq($rec['contentType'], $expect['contentType']);
    }
    foreach (isset($expect['headers']) ? $expect['headers'] : [] as $k => $v) {
        eq(isset($rec['headers'][$k]) ? $rec['headers'][$k] : null, $v, "header $k");
    }
    ok(strpos($rec['headers']['user-agent'], 'davix-h2i-php/') === 0, 'user-agent');
    if (array_key_exists('json', $expect)) {
        eq($rec['json'], $expect['json']);
    }
    if (isset($expect['parts'])) {
        eq(count($rec['parts']), count($expect['parts']), 'part count ' . json_encode($rec['parts']));
        foreach ($expect['parts'] as $i => $p) {
            $got = $rec['parts'][$i];
            eq($got['name'], $p['name'], "part $i name");
            if (isset($p['text'])) {
                eq($got['text'], $p['text'], 'part ' . $p['name'] . ' text');
            }
            if (isset($p['filename'])) {
                eq($got['filename'], $p['filename']);
                eq($got['contentType'], $p['contentType']);
                eq($got['size'], $p['size']);
            }
        }
    }
    ok(strpos($rec['rawQuery'], $apiKey) === false, 'api key must not appear in the URL');
}

$CASES = json_decode(file_get_contents(__DIR__ . '/../../conformance/cases.json'), true);

// ---- wire ------------------------------------------------------------------------------------
foreach ($CASES['wire'] as $c) {
    test('wire: ' . $c['name'], function () use ($c, $CASES) {
        resetMock();
        $h2i = client();
        if (isset($c['call'])) {
            $h2i->call($c['call']['id'], hydrate(isset($c['call']['params']) ? $c['call']['params'] : []), hydrate(isset($c['call']['options']) ? $c['call']['options'] : []));
        } else {
            $h2i->request($c['request']['method'], $c['request']['path'], hydrate(isset($c['request']['options']) ? $c['request']['options'] : []));
        }
        $recs = requests();
        eq(count($recs), 1);
        assertWire($recs[0], $c['expect'], $CASES['apiKey']);
    });
}

test('typed methods are shortcuts for call(): $h2i->images()->resize(...) === call("images.resize")', function () {
    resetMock();
    $h2i = client();
    $h2i->images()->resize(['images' => ['data' => 'x', 'filename' => 'a.png'], 'width' => 5]);
    $h2i->jobs()->get(['id' => 3]);
    $h2i->ai()->documents()->summarize(['text' => 'hello']);
    $recs = requests();
    eq(array_map(function ($r) {
        return $r['method'] . ' ' . $r['path'];
    }, $recs), ['POST /v1/images/resize', 'GET /v1/jobs/3', 'POST /v1/ai/documents/summarize']);
});

foreach ($CASES['forbiddenPaths'] as $p) {
    test('generic request() refuses ' . json_encode($p) . ' and sends nothing', function () use ($p) {
        resetMock();
        foreach ([['GET', []], ['POST', ['json' => []]]] as $x) {
            $threw = false;
            try {
                client()->request($x[0], $p, $x[1]);
            } catch (E\ConfigException $e) {
                $threw = true;
            }
            ok($threw, 'expected ConfigException');
        }
        eq(count(requests()), 0);
    });
}
foreach ($CASES['allowedGenericPaths'] as $p) {
    test('generic request() allows ' . $p, function () use ($p) {
        resetMock();
        client()->request('GET', $p);
        eq(count(requests()), 1);
    });
}
test('generic request() cannot override credentials or host', function () {
    resetMock();
    foreach (['x-api-key', 'Authorization', 'Host'] as $h) {
        $threw = false;
        try {
            client()->request('GET', '/v1/jobs', ['headers' => [$h => 'x']]);
        } catch (E\ConfigException $e) {
            $threw = true;
        }
        ok($threw, "header $h");
    }
    eq(count(requests()), 0);
});

// ---- errors ------------------------------------------------------------------------------------
foreach ($CASES['errors'] as $c) {
    test('error: ' . $c['name'], function () use ($c) {
        resetMock();
        ctl('/__mock/enqueue', $c['queue']);
        $err = null;
        try {
            client()->call($c['call']['id'], hydrate(isset($c['call']['params']) ? $c['call']['params'] : []), hydrate(isset($c['call']['options']) ? $c['call']['options'] : []));
        } catch (\Throwable $e) {
            $err = $e;
        }
        ok($err !== null, 'expected an exception');
        $x = $c['expect'];
        eq(kindOf($err), $x['kind']);
        if (isset($x['code'])) {
            eq($err->errorCode, $x['code']);
        }
        if (isset($x['status'])) {
            eq($err->status, $x['status']);
        }
        if (isset($x['requestId'])) {
            eq($err->requestId, $x['requestId']);
        }
        if (isset($x['hint'])) {
            eq($err->hint, $x['hint']);
        }
        if (isset($x['renewalUrl'])) {
            eq($err->renewalUrl, $x['renewalUrl']);
        }
        if (isset($x['retryable'])) {
            eq($err->retryable, $x['retryable']);
        }
        if (isset($x['detailsField'])) {
            eq($err->details['field'], $x['detailsField']);
        }
        if (isset($x['requestCount'])) {
            eq(count(requests()), $x['requestCount']);
        }
    });
}

// ---- retry ---------------------------------------------------------------------------------------
foreach ($CASES['retry'] as $c) {
    test('retry: ' . $c['name'], function () use ($c) {
        resetMock();
        ctl('/__mock/enqueue', $c['queue']);
        $h2i = client(array_merge(['maxRetryDelayMs' => 50], isset($c['clientOptions']) ? $c['clientOptions'] : []));
        $res = null;
        $err = null;
        try {
            $res = $h2i->call($c['call']['id'], hydrate(isset($c['call']['params']) ? $c['call']['params'] : []), hydrate(isset($c['call']['options']) ? $c['call']['options'] : []));
        } catch (\Throwable $e) {
            $err = $e;
        }
        $recs = requests();
        $x = $c['expect'];
        if (isset($x['error'])) {
            ok($err !== null, 'expected an exception');
            eq(kindOf($err), $x['error']);
        } else {
            ok($err === null, $err ? $err->getMessage() : '');
            eq($res->status, $x['status']);
            eq($res->attempts, $x['attempts']);
        }
        eq(count($recs), $x['requestCount']);
        $keys = array_map(function ($r) {
            return isset($r['headers']['idempotency-key']) ? $r['headers']['idempotency-key'] : null;
        }, $recs);
        if (isset($x['hasIdempotencyKey'])) {
            $all = count($keys) > 0 && count(array_filter($keys)) === count($keys);
            eq($all, $x['hasIdempotencyKey'] && count($recs) > 0, 'keys ' . json_encode($keys));
        }
        if (!empty($x['sameIdempotencyKey'])) {
            eq(count(array_unique($keys)), 1);
        }
        if (isset($x['idempotencyKey'])) {
            eq($keys[0], $x['idempotencyKey']);
        }
        if ($res && !empty($x['hasIdempotencyKey'])) {
            eq($res->idempotencyKey, $keys[0]);
        }
    });
}

test('an automatically generated idempotency key is unique per logical call', function () {
    resetMock();
    $h2i = client();
    $h2i->call('render.html-to-image', ['html' => 'a']);
    $h2i->call('render.html-to-image', ['html' => 'a']);
    $recs = requests();
    $a = $recs[0]['headers']['idempotency-key'];
    $b = $recs[1]['headers']['idempotency-key'];
    ok($a && $b && $a !== $b, 'keys differ');
    ok(preg_match('/^[A-Za-z0-9._:-]{8,128}$/', $a) === 1, 'key format');
});

test('response: requestId comes from the Request-Id header, else the body', function () {
    resetMock();
    ctl('/__mock/enqueue', [['status' => 200, 'headers' => ['request-id' => 'hdr-1'], 'body' => ['request_id' => 'body-1']], ['status' => 200, 'body' => ['request_id' => 'body-2']]]);
    $h2i = client();
    eq($h2i->call('jobs.list')->requestId, 'hdr-1');
    eq($h2i->call('jobs.list')->requestId, 'body-2');
});

test('async: a 202 response exposes accepted() and jobId()', function () {
    resetMock();
    ctl('/__mock/enqueue', [['status' => 202, 'headers' => ['request-id' => 'r202'], 'body' => ['job_id' => 77, 'status_url' => '/v1/jobs/77']]]);
    $res = client()->call('render.html-to-image', ['html' => 'x', 'async' => true]);
    ok($res->accepted() === true, 'accepted');
    eq($res->jobId(), 77);
});

test('live contract slice helpers call the matching GET and return the body', function () {
    resetMock();
    ctl('/__mock/enqueue', [['status' => 200, 'body' => ['name' => 'quality']], ['status' => 200, 'body' => ['code' => 'rate_limit_exceeded']], ['status' => 200, 'body' => ['section' => 'pdfs']]]);
    $c = client();
    eq($c->contractField('images.optimize', 'quality'), ['name' => 'quality']);
    eq($c->contractError('rate_limit_exceeded'), ['code' => 'rate_limit_exceeded']);
    eq($c->capabilities()->section('pdfs'), ['section' => 'pdfs']);
    $paths = array_map(function ($r) { return $r['path']; }, requests());
    eq($paths, ['/v1/contract/endpoints/images%2Eoptimize/fields/quality', '/v1/contract/errors/rate_limit_exceeded', '/v1/capabilities/pdfs']);
});

test('204 No Content (DELETE /v1/presets/{id}) resolves with data null', function () {
    resetMock();
    ctl('/__mock/enqueue', [['status' => 204, 'body' => '']]);
    $res = client()->call('presets.{id}.delete', ['id' => 'p-1']);
    eq($res->status, 204);
    ok($res->data === null, 'data must be null');
});

test('response->files() lists the signed output URLs', function () {
    resetMock();
    $res = client()->call('images.resize', ['images' => ['data' => 'x', 'filename' => 'a.png'], 'width' => 5]);
    eq(count($res->files()), 1);
    ok(preg_match('#/image/out-1\.png$#', $res->files()[0]['url']) === 1, 'url');
});

test('Bearer auth scheme', function () {
    resetMock();
    client(['authScheme' => 'bearer'])->call('key.verify');
    $r = requests()[0];
    global $CASES;
    eq($r['headers']['authorization'], 'Bearer ' . $CASES['apiKey']);
    ok(!isset($r['headers']['x-api-key']), 'no x-api-key');
});

test('API keys never travel in the URL or the body', function () {
    resetMock();
    $h2i = client();
    $h2i->call('files.list', ['page' => 1]);
    $h2i->call('presets.post', ['name' => 'n', 'definition' => ['width' => 1]]);
    foreach (requests() as $r) {
        ok(strpos($r['rawQuery'], 'key') === false, 'no key in url');
        ok(strpos(json_encode(isset($r['json']) ? $r['json'] : ''), 'api_key') === false, 'no api_key in body');
    }
});

test('download(): same-host signed URL, API key never sent', function () {
    global $base;
    resetMock();
    $h2i = client();
    $out = $h2i->download($base . '/image/abc.png?exp=1&sig=2');
    eq($out['body'], 'PNGDATA');
    $r = requests()[0];
    ok(!isset($r['headers']['x-api-key']) && !isset($r['headers']['authorization']), 'no credentials sent');
    $dest = sys_get_temp_dir() . '/davix-h2i-dl-' . getmypid() . '.png';
    $saved = $h2i->download(['url' => $base . '/pdf/x.pdf?exp=1&sig=2'], ['dest' => $dest]);
    eq(file_get_contents($saved['path']), 'PNGDATA');
    unlink($dest);
});

test('download(): refuses other hosts and non-output paths', function () {
    global $base;
    resetMock();
    $h2i = client();
    foreach (['https://evil.example/image/abc.png', $base . '/v1/account', $base . '/image/../v1/account'] as $u) {
        $threw = false;
        try {
            $h2i->download($u);
        } catch (E\ConfigException $e) {
            $threw = true;
        }
        ok($threw, $u);
    }
    eq(count(requests()), 0);
});

test('client construction refuses insecure and malformed configuration', function () {
    foreach ([[], ['apiKey' => 'k', 'baseUrl' => 'http://api.example.com'], ['apiKey' => "k\n", 'baseUrl' => 'https://api.example.com'], ['apiKey' => 'k', 'baseUrl' => 'https://u:p@api.example.com']] as $opts) {
        $threw = false;
        try {
            new Client($opts);
        } catch (E\ConfigException $e) {
            $threw = true;
        }
        ok($threw, json_encode($opts));
    }
    new Client(['apiKey' => 'k', 'baseUrl' => 'http://localhost:3000']);
});

// ---- metadata ------------------------------------------------------------------------------------
foreach ($CASES['schema'] as $c) {
    test('schema(' . $c['id'] . ')->fields["' . $c['field'] . '"]->' . $c['prop'] . ' is exposed', function () use ($c) {
        $f = client()->schema($c['id'])->fields[$c['field']];
        $v = $f->raw;
        foreach (explode('.', $c['prop']) as $k) {
            $v = is_array($v) && array_key_exists($k, $v) ? $v[$k] : null;
        }
        if ($c['prop'] === 'required') {
            $v = $f->required;
        }
        eq($v, $c['expected']);
    });
}
foreach ($CASES['behavior'] as $c) {
    test('schema(' . $c['id'] . ') ' . $c['field'] . ' behavior describes how the SERVER treats bad values', function () use ($c) {
        $fields = client()->schema($c['id'])->fields;
        if (isset($fields[$c['field']])) {
            $leaf = $fields[$c['field']];
        } else {
            $parts = explode('.', $c['field']);
            $leaf = $fields[array_shift($parts)];
            foreach ($parts as $p) {
                $leaf = $leaf->properties[$p];
            }
        }
        if (isset($c['onOutOfRange'])) {
            eq($leaf->behavior['onOutOfRange'], $c['onOutOfRange']);
        }
        if (isset($c['onInvalid'])) {
            eq($leaf->behavior['onInvalid'], $c['onInvalid']);
        }
    });
}
foreach ($CASES['validate'] as $c) {
    test('validate(' . $c['id'] . ') ' . json_encode(array_keys($c['params'])), function () use ($c) {
        $r = client()->schema($c['id'])->validate(hydrate($c['params']));
        eq($r['valid'], $c['valid']);
        $e = array_map(function ($x) {
            return $x['path'];
        }, $r['errors']);
        $w = array_map(function ($x) {
            return $x['path'];
        }, $r['warnings']);
        sort($e);
        sort($w);
        $ee = $c['errorPaths'];
        $ww = $c['warningPaths'];
        sort($ee);
        sort($ww);
        eq($e, $ee);
        eq($w, $ww);
    });
}
foreach ($CASES['enums'] as $c) {
    test('Enums\\' . $c['name'] . '::' . $c['key'] . ' === ' . json_encode($c['value']), function () use ($c) {
        eq(constant('Davix\\H2I\\Enums\\' . $c['name'] . '::' . $c['key']), $c['value']);
    });
}
test('enum classes cover exactly the values the contract declares', function () {
    $contract = json_decode(file_get_contents(__DIR__ . '/../resources/contract.json'), true);
    foreach ($contract['enums'] as $e) {
        $cls = 'Davix\\H2I\\Enums\\' . $e['name'];
        $vals = $cls::values();
        $a = $vals;
        $b = $e['values'];
        sort($a);
        sort($b);
        eq($a, $b, $e['name']);
    }
});
test('every error code in the contract has a constant', function () {
    $contract = json_decode(file_get_contents(__DIR__ . '/../resources/contract.json'), true);
    $codes = array_map(function ($e) {
        return $e['code'];
    }, $contract['errors']);
    $a = \Davix\H2I\ErrorCodes::all();
    sort($a);
    sort($codes);
    eq($a, $codes);
});
test('static capabilities need no request and expose endpoints, actions, enums and limits', function () use ($CASES) {
    resetMock();
    $h2i = client();
    $cat = $h2i->capabilities()->static_($CASES['capabilities']['staticCategory']);
    ok(count($cat) >= $CASES['capabilities']['staticMinEndpoints'], 'endpoint count');
    $resize = null;
    $pipeline = null;
    foreach ($cat as $e) {
        if ($e['id'] === 'images.resize') {
            $resize = $e;
        }
        if ($e['id'] === 'images.pipeline') {
            $pipeline = $e;
        }
    }
    eq($resize['enumFields']['resizeMode']['values'], ['fit', 'cover', 'pad', 'force']);
    eq($resize['limits']['trimThreshold']['maximum'], 255);
    ok(in_array('resize', $pipeline['actions'], true) && in_array('watermark', $pipeline['actions'], true), 'pipeline actions');
    eq(count(requests()), 0);
});
test('runtime capabilities call GET /v1/capabilities; account capabilities call usage/subscription/account', function () {
    resetMock();
    $h2i = client();
    ctl('/__mock/enqueue', [['status' => 200, 'body' => ['images' => ['resize' => ['available' => true]], 'scope' => 'runtime']]]);
    $all = $h2i->capabilities()->runtime();
    eq($all->data['scope'], 'runtime');
    ctl('/__mock/enqueue', [['status' => 200, 'body' => ['images' => ['resize' => ['available' => true]]]]]);
    $images = $h2i->capabilities()->runtime('images');
    eq($images->data, ['resize' => ['available' => true]]);
    $h2i->capabilities()->account();
    $paths = array_map(function ($r) {
        return $r['path'];
    }, requests());
    sort($paths);
    eq($paths, ['/v1/account', '/v1/capabilities', '/v1/capabilities', '/v1/subscription', '/v1/usage']);
});
test('refreshContract() switches schema() to the live contract; the bundled one stays reachable', function () {
    resetMock();
    $h2i = client();
    $live = $h2i->refreshContract();
    eq($h2i->contract()['hash'], $live['hash']);
    eq($h2i->schema('images.resize')->fields['width']->minimum, 1);
    $h2i->resetContract();
    $recs = requests();
    eq($recs[0]['path'], '/v1/contract');
    ok(!isset($recs[0]['headers']['x-api-key']), 'the public contract needs no key');
});
test('refreshContract() refuses a contract with an incompatible metadata schema', function () {
    resetMock();
    ctl('/__mock/enqueue', [['status' => 200, 'body' => ['metadataSchemaVersion' => 2, 'endpoints' => [], 'contractVersion' => '9.0.0']]]);
    $threw = false;
    try {
        client()->refreshContract();
    } catch (E\ConfigException $e) {
        $threw = true;
    }
    ok($threw, 'expected ConfigException');
});
test('local validation is opt-in and never blocks what the server would clamp', function () {
    resetMock();
    $h2i = client(['validate' => true]);
    $threw = false;
    try {
        $h2i->call('images.resize', ['width' => 5]);
    } catch (E\ConfigException $e) {
        $threw = true;
    }
    ok($threw, 'missing required file');
    $h2i->call('images.transform', ['images' => ['data' => 'x', 'filename' => 'a.png'], 'enhance.blur' => 9999]);
    eq(count(requests()), 1);
});
test('in-memory and on-disk file inputs both work (path strings only for contract file fields)', function () {
    resetMock();
    $tmp = tempnam(sys_get_temp_dir(), 'h2i') . '.png';
    file_put_contents($tmp, 'DISKBYTES');
    $h2i = client();
    $h2i->images()->resize(['images' => $tmp, 'width' => 2]);
    $h2i->images()->resize(['images' => fopen($tmp, 'r'), 'width' => 2]);
    $recs = requests();
    eq($recs[0]['parts'][0]['size'], 9);
    eq($recs[0]['parts'][0]['contentType'], 'image/png');
    eq($recs[1]['parts'][0]['size'], 9);
    unlink($tmp);
});

test('the API key never shows up in var_dump/print_r and the client cannot be serialized', function () use ($base) {
    $h2i = new \Davix\H2I\Client(['apiKey' => 'sk_live_SECRETSECRET', 'baseUrl' => $base]);
    ob_start();
    var_dump($h2i);
    print_r($h2i);
    $out = ob_get_clean();
    ok(strpos($out, 'SECRETSECRET') === false, 'key leaked in a dump');
    $threw = false;
    try {
        serialize($h2i);
    } catch (\Throwable $e) {
        $threw = true;
    }
    ok($threw, 'serialize() must throw');
});

echo "\n" . $GLOBALS['passed'] . " passed, " . $GLOBALS['failed'] . " failed\n";
exit($GLOBALS['failed'] ? 1 : 0);
