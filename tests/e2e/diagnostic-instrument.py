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

# Compare the exact incoming COSE slice with the library's re-encoding; log
# only metadata. Reflection is confined to this disposable diagnostic copy.
loader=p.parent.parent/'vendor/web-auth/webauthn-lib/src/Denormalizer/AuthenticatorDataDenormalizer.php'
s=loader.read_text()
before='            $credentialPublicKey = $this->decoder->decode($authDataStream);'
after='            $attestedCredentialData = AttestedCredentialData::create($aaguid, $credentialId, (string) $credentialPublicKey);'
assert s.count(before)==1 and s.count(after)==1
s=s.replace(before,'''            $position = new \\ReflectionProperty(StringStream::class, 'totalRead');
            $start = $position->getValue($authDataStream);
'''+before+'''
            $end = $position->getValue($authDataStream);''')
s=s.replace(after,'''            $original = substr($authData, $start, $end-$start);
            $encoded = (string) $credentialPublicKey;
            if ($original !== $encoded) {
                $offset = 0;
                while ($offset < min(strlen($original),strlen($encoded)) && $original[$offset] === $encoded[$offset]) { ++$offset; }
                error_log('AYPK_FIXTURE_DIAG COSE reencode differs input_length='.strlen($original).' output_length='.strlen($encoded).' first_difference_offset='.$offset);
            } else {
                error_log('AYPK_FIXTURE_DIAG COSE reencode identical length='.strlen($original));
            }
            $attestedCredentialData = AttestedCredentialData::create($aaguid, $credentialId, $encoded);''')
loader.write_text(s)
