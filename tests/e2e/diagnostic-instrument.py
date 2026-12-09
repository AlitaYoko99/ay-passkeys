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


# Do not touch the denormalizer, its cast, or the decoder.
# Inspect the original binary input and the credential record ONLY after a
# failure in the algorithm check. All key bytes stay in process memory.
checker=p.parent.parent/'vendor/web-auth/webauthn-lib/src/CeremonyStep/CheckAlgorithm.php'
s=checker.read_text()
needle='        $coseKey = $this->getCoseKey($credentialPublicKey);'
assert s.count(needle)==1
s=s.replace(needle,'''        try {
            $coseKey = $this->getCoseKey($credentialPublicKey);
        } catch (\\Throwable $failure) {
            try {
                $data = $authenticatorResponse->attestationObject->authData->authData;
                $credentialLength = unpack('n', substr($data, 53, 2))[1];
                $offset = 55 + $credentialLength;
                $raw = substr($data, $offset);
                $stream = new StringStream($raw);
                $parsed = Decoder::create()->decode($stream);
                $position = new \\ReflectionProperty(StringStream::class, 'totalRead');
                $original = substr($raw, 0, $position->getValue($stream));
                $stream->close();
                $fromResponse = $authenticatorResponse->attestationObject->authData->attestedCredentialData->credentialPublicKey;
                $difference = 0;
                while ($difference < min(strlen($original), strlen($credentialPublicKey)) && $original[$difference] === $credentialPublicKey[$difference]) { ++$difference; }
                $reencoded = (string) $parsed;
                error_log('AYPK_FIXTURE_DIAG algorithm_failure original_len=' . strlen($original) . ' response_len=' . strlen($fromResponse) . ' record_len=' . strlen($credentialPublicKey) . ' original_equals_record=' . (int) ($original === $credentialPublicKey) . ' response_equals_record=' . (int) ($fromResponse === $credentialPublicKey) . ' reencoded_equals_original=' . (int) ($reencoded === $original) . ' first_difference_offset=' . $difference);
                try {
                    $this->getCoseKey($original);
                    error_log('AYPK_FIXTURE_DIAG original_key_algorithm_decode=success');
                } catch (\\Throwable $retry) {
                    error_log('AYPK_FIXTURE_DIAG original_key_algorithm_decode=failed ' . get_class($retry) . ' ' . basename($retry->getFile()) . ':' . $retry->getLine());
                }
                try {
                    $this->getCoseKey($credentialPublicKey);
                    error_log('AYPK_FIXTURE_DIAG record_key_second_decode=success');
                } catch (\\Throwable $retry) {
                    error_log('AYPK_FIXTURE_DIAG record_key_second_decode=failed ' . get_class($retry) . ' ' . basename($retry->getFile()) . ':' . $retry->getLine());
                }
            } catch (\\Throwable $diagnosticFailure) {
                error_log('AYPK_FIXTURE_DIAG comparison_failed ' . get_class($diagnosticFailure) . ' ' . basename($diagnosticFailure->getFile()) . ':' . $diagnosticFailure->getLine());
            }
            // Never allow a second attempt to turn a failed validation into success.
            throw $failure;
        }''')
checker.write_text(s)
