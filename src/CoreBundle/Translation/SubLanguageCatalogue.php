<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Translation;

use Chamilo\CoreBundle\Entity\Language;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Translation\Loader\PoFileLoader;
use Throwable;

use const PREG_SET_ORDER;
use const PREG_SPLIT_DELIM_CAPTURE;

/** File operations for the administrative sub-language editor, not the compiled catalogues. */
final class SubLanguageCatalogue
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {}

    /**
     * @return array{items: list<array{key: string, english: string, parent: string, translation: string}>, total: int}
     */
    public function search(Language $language, string $term, int $offset, int $limit): array
    {
        $parent = $language->getParent();
        if (!$parent instanceof Language) {
            throw new RuntimeException('The sub-language does not exist.');
        }
        $english = $this->english();
        $parentMessages = $this->readBase($parent->getIsocode());
        $overrides = $this->read($this->path($language), $language->getIsocode());
        $items = [];
        $total = 0;
        foreach ($english as $key => $value) {
            $key = (string) $key;
            $parentValue = $parentMessages[$key] ?? $value;
            $translation = $overrides[$key] ?? '';
            if ('' === $key || (false === mb_stripos($key, $term)
                && false === mb_stripos($value, $term)
                && false === mb_stripos($parentValue, $term)
                && false === mb_stripos($translation, $term))) {
                continue;
            }
            if ($total++ < $offset || \count($items) >= $limit) {
                continue;
            }
            $items[] = [
                'key' => $key,
                'english' => $value,
                'parent' => $parentValue,
                'translation' => $translation,
            ];
        }

        return ['items' => $items, 'total' => $total];
    }

    public function create(Language $language): void
    {
        $path = $this->path($language);
        if (file_exists($path) || is_link($path)) {
            throw new RuntimeException('The language file already exists.');
        }
        $header = "msgid \"\"\nmsgstr \"\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n";
        $this->write($path, $header, $language->getIsocode(), []);
    }

    /**
     * The caller holds the language administration lock for the entire operation.
     */
    public function save(Language $language, string $key, string $translation, string $previous): bool
    {
        if ('' === $key || !\array_key_exists($key, $this->english())) {
            throw new RuntimeException('Invalid translation key.');
        }
        $path = $this->path($language);
        $iso = $language->getIsocode();
        $before = $this->read($path, $iso);
        if (($before[$key] ?? '') !== $previous) {
            return false;
        }
        $contents = file_get_contents($path);
        if (false === $contents) {
            throw new RuntimeException('Failed to read language file.');
        }
        $next = self::replaceTerm($contents, $key, $translation);
        if ('' === $translation) {
            unset($before[$key]);
        } else {
            $before[$key] = $translation;
        }
        $this->write($path, $next, $iso, $before);

        return true;
    }

    /**
     * Preserve unrelated entries and comments. Refuse unusual or ambiguous entries rather than
     * rewriting the entire catalogue or damaging plurals, contexts or old custom translations.
     */
    public static function replaceTerm(string $contents, string $key, string $translation): string
    {
        if ('' === $key || 1 !== preg_match('/^[^\x00-\x08\x0B\x0C\x0E-\x1F\x7F]*$/uD', $key)
            || 1 !== preg_match('/^[^\x00-\x08\x0B\x0C\x0E-\x1F\x7F]*$/uD', $translation)) {
            throw new RuntimeException('Invalid translation content.');
        }
        $blocks = preg_split('/(\r?\n[ \t]*\r?\n)/', $contents, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (false === $blocks) {
            throw new RuntimeException('Invalid language file.');
        }
        $found = false;
        foreach ($blocks as $index => $block) {
            if (0 !== $index % 2) {
                continue;
            }
            preg_match_all('/^msgid[ \t]+("[^\r\n]*")((?:\r?\n"[^\r\n]*")*)/m', $block, $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                $lines = preg_split('/\r?\n/', $match[1].$match[2]);
                $decoded = '';
                foreach ($lines ?: [] as $line) {
                    $decoded .= stripcslashes(substr($line, 1, -1));
                }
                if ($decoded !== $key) {
                    continue;
                }
                if ($found || 1 !== \count($matches) || preg_match('/^(?:msgctxt|msgid_plural|msgstr\[)|^#,.*\bfuzzy\b/m', $block)) {
                    throw new RuntimeException('This translation entry cannot be edited safely.');
                }
                $found = true;
                if ('' === $translation) {
                    $blocks[$index] = '';

                    continue;
                }
                $replacement = preg_replace_callback(
                    '/^msgstr[ \t]+"[^\r\n]*"(?:\r?\n"[^\r\n]*")*/m',
                    static fn (): string => 'msgstr '.self::quote($translation),
                    $block,
                    -1,
                    $count
                );
                if (null === $replacement || 1 !== $count) {
                    throw new RuntimeException('This translation entry cannot be edited safely.');
                }
                $blocks[$index] = $replacement;
            }
        }
        if ($found || '' === $translation) {
            return implode('', $blocks);
        }

        return rtrim($contents, "\r\n")."\n\nmsgid ".self::quote($key)."\nmsgstr ".self::quote($translation)."\n";
    }

    /**
     * Only a stored child ISO code can address a custom catalogue.
     */
    public function path(Language $language): string
    {
        $iso = $language->getIsocode();
        if (!$language->getParent() || 1 !== preg_match('/^[A-Za-z0-9_]{1,8}$/D', $iso)) {
            throw new RuntimeException('Invalid sub-language.');
        }
        $dir = $this->projectDir.'/var/translations';
        $path = $dir.'/messages.'.$iso.'.po';
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new RuntimeException('Invalid language file.');
        }

        return $path;
    }

    private static function quote(string $value): string
    {
        return '"'.addcslashes($value, "\\\"\n\r\t").'"';
    }

    /**
     * @return array<array-key, string>
     */
    private function english(): array
    {
        return $this->readBase('en_US', true);
    }

    /**
     * @return array<array-key, string>
     */
    private function readBase(string $iso, bool $required = false): array
    {
        if (1 !== preg_match('/^[A-Za-z0-9_]{1,8}$/D', $iso)) {
            throw new RuntimeException('Invalid language code.');
        }
        foreach (array_unique([$iso, explode('_', $iso)[0]]) as $candidate) {
            $path = $this->projectDir.'/translations/messages.'.$candidate.'.po';
            if (is_file($path)) {
                return $this->read($path, $iso);
            }
        }
        if ($required) {
            throw new RuntimeException('Language file does not exist.');
        }

        return [];
    }

    /**
     * @return array<array-key, string>
     */
    private function read(string $path, string $iso): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException('Language file does not exist.');
        }

        return (new PoFileLoader())->load($path, $iso, 'messages')->all('messages');
    }

    /**
     * @param array<array-key, string> $expected
     */
    private function write(string $path, string $contents, string $iso, array $expected): void
    {
        $dir = \dirname($path);
        if (!is_dir($dir) || !is_writable($dir)) {
            throw new RuntimeException('The var/translations directory is not writable.');
        }
        $tmp = tempnam($dir, '.language-');
        if (false === $tmp || \dirname($tmp) !== $dir) {
            if (false !== $tmp) {
                @unlink($tmp);
            }

            throw new RuntimeException('Failed to write language file.');
        }

        try {
            if (\strlen($contents) !== file_put_contents($tmp, $contents)) {
                throw new RuntimeException('Failed to write language file.');
            }
            // Validate the actual Symfony loader result, including every unrelated term.
            $actual = $this->read($tmp, $iso);
            ksort($actual);
            ksort($expected);
            if ($actual !== $expected) {
                throw new RuntimeException('The language file could not be updated safely.');
            }
            $mode = is_file($path) ? fileperms($path) : 0664;
            if (false === $mode || !chmod($tmp, $mode & 0777) || !rename($tmp, $path)) {
                throw new RuntimeException('Failed to write language file.');
            }
        } catch (Throwable $e) {
            @unlink($tmp);

            throw $e;
        }
    }
}
