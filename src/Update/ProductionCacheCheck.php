<?php

declare(strict_types=1);

namespace Lebensbaum\ContaoSystemInfoBundle\Update;

use Contao\CoreBundle\EventListener\PrettyErrorScreenListener;
use Contao\CoreBundle\Routing\ResponseContext\Csp\CspHandlerFactory;
use PhpToken;
use ReflectionMethod;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/** A successful console boot need not instantiate the HTTP listeners. Never load a cached PHP file here. */
final class ProductionCacheCheck
{
    private const KERNEL = 'Contao_ManagerBundle_HttpKernel_ContaoKernelProdContainer.php';
    public const CSP = 'CspHandlerFactory erhält im aktuellen Produktionscache eine Zahl statt eines URL-Generators.';
    public const LISTENER = 'Der aktuelle Produktionscache übergibt 7 statt 8 Argumente an PrettyErrorScreenListener.';

    public static function mismatch(string $project): ?string
    {
        $prod = $project.'/var/cache/prod';
        $bootstrap = self::source($prod.'/'.self::KERNEL);
        // Ignore .legacy containers and caches left over from earlier builds.
        if (!preg_match("~include\\s+__DIR__\\s*\\.\\s*'/([A-Za-z0-9_]+)/".preg_quote(self::KERNEL, '~')."'~", $bootstrap, $match)
            || is_link($prod.'/'.$match[1])) {
            return null;
        }
        $dir = $prod.'/'.$match[1].'/';
        foreach ([self::KERNEL, 'getContao_Routing_ResponseContext_CspHandlerFactoryService.php', 'getContao_Listener_PrettyErrorScreenService.php'] as $file) {
            $source = self::source($dir.$file);
            foreach ([CspHandlerFactory::class, PrettyErrorScreenListener::class] as $class) {
                if (!str_contains($source, 'new \\'.$class.'(') || !method_exists($class, '__construct')) {
                    continue;
                }
                $constructor = new ReflectionMethod($class, '__construct');
                foreach (self::calls($source, $class) as $args) {
                    if (CspHandlerFactory::class === $class && isset($args[1])
                        && preg_match('/^\d+$/D', $args[1])
                        && (string) ($constructor->getParameters()[1] ?? null)?->getType() === UrlGeneratorInterface::class) {
                        return self::CSP;
                    }
                    if (PrettyErrorScreenListener::class === $class && 7 === count($args)
                        && 8 === $constructor->getNumberOfRequiredParameters()) {
                        return self::LISTENER;
                    }
                }
            }
        }
        return null;
    }

    private static function source(string $path): string
    {
        if (is_link($path) || !is_file($path) || !is_readable($path) || filesize($path) > 8388608) {
            return '';
        }
        return (string) @file_get_contents($path);
    }

    /** @return \Generator<int,list<string>> */
    private static function calls(string $source, string $class): \Generator
    {
        foreach (explode("\n", $source) as $line) {
            if (!str_contains($line, 'new \\'.$class.'(')) {
                continue;
            }
            $tokens = array_values(array_filter(PhpToken::tokenize('<?php '.$line), static fn (PhpToken $t) => !$t->isIgnorable()));
            foreach ($tokens as $i => $token) {
                if (T_NEW !== $token->id || '\\'.$class !== ($tokens[$i+1]->text ?? '') || '(' !== ($tokens[$i+2]->text ?? '')) {
                    continue;
                }
                $args = [];
                $arg = '';
                $depth = 0;
                foreach (array_slice($tokens, $i+3) as $part) {
                    if (0 === $depth && in_array($part->text, [',', ')'], true)) {
                        if ('' !== $arg) {
                            $args[] = $arg;
                        }
                        if (')' === $part->text) {
                            yield $args;
                            break;
                        }
                        $arg = '';
                        continue;
                    }
                    $depth += match ($part->text) {
                        '(', '[', '{' => 1,
                        ')', ']', '}' => -1,
                        default => 0,
                    };
                    $arg .= $part->text;
                }
            }
        }
    }
}
