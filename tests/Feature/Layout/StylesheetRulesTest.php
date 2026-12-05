<?php

use Symfony\Component\Finder\Finder;

/**
 * Collect "path:line: text" offenders for every line of the files under a
 * directory that match the pattern.
 *
 * @param  list<string>  $exclude  File names to skip.
 * @return list<string>
 */
function ruleViolations(string $directory, string $extension, string $pattern, array $exclude = []): array
{
    $violations = [];
    $files = (new Finder)->files()->in(base_path($directory))->name('*.'.$extension);

    foreach ($files as $file) {
        if (in_array($file->getFilename(), $exclude, true)) {
            continue;
        }

        foreach (preg_split('/\R/', $file->getContents()) as $number => $line) {
            if (preg_match($pattern, $line)) {
                $violations[] = $file->getRelativePathname().':'.($number + 1).': '.trim($line);
            }
        }
    }

    return $violations;
}

test('the stylesheets use no px units', function () {
    expect(ruleViolations('resources/scss', 'scss', '/\d(?:\.\d+)?px\b/i'))->toBe([]);
});

test('the views carry no inline style attributes', function () {
    expect(ruleViolations('resources/views', 'php', '/\sstyle\s*=\s*["\']/i'))->toBe([]);
});

test('colour literals live only in the tokens file', function () {
    $pattern = '/#[0-9a-f]{3,8}\b|\brgba?\(|\bhsla?\(/i';

    expect(ruleViolations('resources/scss', 'scss', $pattern, ['_tokens.scss']))->toBe([]);
});
