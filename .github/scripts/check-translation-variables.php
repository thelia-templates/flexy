<?php

declare(strict_types=1);

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*
 * Every translation in translations/<domain>.<locale>.<php|yaml> must keep the variables of its
 * en_US reference (`%name%`, `{name}`). A variable that is translated, misspelt or split (`% ref`)
 * is printed as is, and the page goes out without the value it should carry.
 *
 *     php .github/scripts/check-translation-variables.php [<autoload.php>]
 *
 * PHP catalogues need nothing else. YAML catalogues need Symfony's Yaml component: pass the
 * Composer autoloader of a project that has it, such as a Thelia checkout.
 */

use Symfony\Component\Yaml\Yaml;

const REFERENCE_LOCALE = 'en_US';
const VARIABLE_PATTERN = '/%[A-Za-z_][A-Za-z0-9_]*%?|\{[A-Za-z_][A-Za-z0-9_]*\}/';

if (isset($argv[1])) {
    require $argv[1];
}

/**
 * @return list<string>
 */
function variables(string $message): array
{
    preg_match_all(VARIABLE_PATTERN, $message, $matches);
    $variables = array_values(array_unique($matches[0]));
    sort($variables);

    return $variables;
}

/**
 * @param array<mixed> $messages
 *
 * @return array<string, mixed> the messages of a nested catalogue under their dotted keys, as the translator reads them
 */
function flatten(array $messages, string $prefix = ''): array
{
    $flat = [];

    foreach ($messages as $key => $message) {
        if (is_array($message)) {
            $flat += flatten($message, $prefix.$key.'.');

            continue;
        }

        $flat[$prefix.$key] = $message;
    }

    return $flat;
}

/**
 * @return array<string, mixed>
 */
function catalogue(string $path): array
{
    if (str_ends_with($path, '.php')) {
        $messages = require $path;
    } elseif (class_exists(Yaml::class)) {
        $messages = Yaml::parseFile($path);
    } else {
        fwrite(\STDERR, sprintf("%s is a YAML catalogue: pass an autoloader that provides symfony/yaml.\n", basename($path)));

        exit(2);
    }

    return is_array($messages) ? flatten($messages) : [];
}

$translationsDirectory = dirname(__DIR__, 2).'/translations';
$referencePaths = glob($translationsDirectory.'/*.'.REFERENCE_LOCALE.'.{php,yaml,yml}', \GLOB_BRACE) ?: [];

if ([] === $referencePaths) {
    fwrite(\STDERR, sprintf("No %s catalogue in %s.\n", REFERENCE_LOCALE, $translationsDirectory));

    exit(2);
}

$checked = 0;
$broken = [];

foreach ($referencePaths as $referencePath) {
    $domain = explode('.', basename($referencePath))[0];
    $references = catalogue($referencePath);

    foreach (glob($translationsDirectory.'/'.$domain.'.*.{php,yaml,yml}', \GLOB_BRACE) ?: [] as $path) {
        if ($path === $referencePath) {
            continue;
        }

        foreach (catalogue($path) as $id => $translation) {
            if (!is_string($translation) || '' === $translation) {
                continue;
            }

            ++$checked;
            // A message the reference does not list is its own reference, as for the translator.
            $reference = is_string($references[$id] ?? null) ? $references[$id] : (string) $id;

            if (variables($reference) !== variables($translation)) {
                $broken[] = sprintf(
                    '%s: %s expects %s, has %s',
                    basename($path),
                    json_encode((string) $id, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
                    implode(' ', variables($reference)) ?: 'none',
                    implode(' ', variables($translation)) ?: 'none',
                );
            }
        }
    }
}

if ([] !== $broken) {
    fwrite(\STDERR, sprintf("%d translation(s) do not keep the variables of their reference:\n  %s\n", count($broken), implode("\n  ", $broken)));

    exit(1);
}

printf("%d translations checked, every one keeps the variables of its reference.\n", $checked);
