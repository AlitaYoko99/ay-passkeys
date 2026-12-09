"""CI-only instrumentation: never shipped. No exception messages, args, secrets or payloads."""
from pathlib import Path
import sys
p=Path(sys.argv[1])
s=p.read_text()
for method,next_method in [('beginCore','finish'),('finishCore','manage')]:
    start=s.index('    public static function '+method+'(')
    end=s.index('    public static function '+next_method+'(',start)
    segment=s[start:end]
    catch='} catch (\\Throwable $e) {\n            return new \\WP_Error('
    assert segment.count(catch)==1,method
    diagnostic="""} catch (\\Throwable $e) {
            $frames = [];
            foreach (array_slice($e->getTrace(), 0, 5) as $frame) {
                $frames[] = basename($frame['file'] ?? 'unknown') . ':' . (int) ($frame['line'] ?? 0);
            }
            error_log('AYPK_FIXTURE_DIAG METHOD ' . get_class($e) . ' ' . basename($e->getFile()) . ':' . $e->getLine() . ' ' . implode(',', $frames));
            return new \\WP_Error(""".replace('METHOD',method)
    s=s[:start]+segment.replace(catch,diagnostic)+s[end:]
p.write_text(s)
