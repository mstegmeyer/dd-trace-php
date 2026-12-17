--TEST--
proc_close() is not disturbed by the span association of the exec integration
--DESCRIPTION--
The exec integration associates its span with the proc resource by appending an
entry to the pipes of the process. Since PHP 8.4.29 and 8.5.14, proc_close()
and the proc resource destructor read the stream flags of every pipe. If that
entry is not a real stream, PHP reads out of bounds and randomly refuses to
close the process ("Cannot close the process, as one of its pipes must not be
manually closed"), returning -1. See GitHub issue #4650.
--SKIPIF--
<?php if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') die('skip: test uses a POSIX shell'); ?>
--ENV--
DD_TRACE_AUTO_FLUSH_ENABLED=0
DD_TRACE_GENERATE_ROOT_SPAN=0
DD_TRACE_LOG_LEVEL=error
--FILE--
<?php
include __DIR__ . '/../../sandbox/dd_dumper.inc';

$warnings = [];
set_error_handler(function ($errno, $errstr) use (&$warnings) {
    $warnings[$errstr] = ($warnings[$errstr] ?? 0) + 1;
    return true;
});

$iterations = 100;
$badExitCodes = 0;
$withPipes = [["pipe", "r"], ["pipe", "w"], ["pipe", "w"]];
for ($i = 0; $i < $iterations; $i++) {
    // alternate between a process with and without pipes
    if ($i % 2) {
        $proc = proc_open('echo foo; exit 3', $withPipes, $pipes);
    } else {
        $proc = proc_open('exit 3', [], $pipes);
    }
    if ($pipes) {
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
    }
    if (proc_close($proc) !== 3) {
        $badExitCodes++;
    }
}

// the proc resource destructor also inspects the pipes
for ($i = 0; $i < $iterations; $i++) {
    $proc = proc_open('exit 0', [], $pipes);
    while (proc_get_status($proc)['running']) {
        usleep(1000);
    }
    unset($proc);
}

restore_error_handler();

echo "bad exit codes: $badExitCodes\n";
var_dump($warnings);

$spans = dd_clean_spans();
$exitCodes = [];
foreach ($spans as $span) {
    if ($span['name'] === 'command_execution') {
        $code = $span['attributes']['cmd.exit_code'] ?? 'none';
        $exitCodes[$code] = ($exitCodes[$code] ?? 0) + 1;
    }
}
ksort($exitCodes);
var_dump($exitCodes);
?>
--EXPECT--
bad exit codes: 0
array(0) {
}
array(2) {
  [0]=>
  int(100)
  [3]=>
  int(100)
}
