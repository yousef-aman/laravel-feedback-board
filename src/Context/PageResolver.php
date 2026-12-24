<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Context;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Routing\ViewController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Throwable;

final class PageResolver
{
    private const OWN_NAMESPACE = 'YousefAman\\FeedbackBoard\\';

    private const OWN_TESTS_NAMESPACE = 'YousefAman\\FeedbackBoard\\Tests\\';

    public function __construct(private readonly string $root) {}

    /**
     * @return array{path: string, route?: array{name?: string, uri: string},
     *   handler?: array{kind: string, class?: string, method?: string, file?: string, line?: int}}|null
     */
    public function resolve(?string $url, Request $current): ?array
    {
        if ($url === null || $url === '') {
            return null;
        }

        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);

        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        // Not compared with the request's: behind a proxy they differ from what the browser sees.
        $host = strtolower($parts['host']);
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        $path = $this->pathWithoutBase($parts['path'] ?? '/', $current->getBasePath());
        $page = ['path' => $path];

        try {
            $route = $this->match($scheme, $host, $port, $path);

            if ($route === null) {
                return $page;
            }

            $name = $route->getName();

            // The route cache names an unnamed route "generated::<random>".
            $page['route'] = array_filter([
                'name' => is_string($name) && str_starts_with($name, 'generated::') ? null : $name,
                'uri' => $route->uri(),
            ], fn ($value) => $value !== null);

            $handler = $this->handler($route);

            if ($handler !== null) {
                $page['handler'] = $handler;
            }
        } catch (Throwable) {
            // Whatever was worked out before the failure is kept.
        }

        return $page;
    }

    private function pathWithoutBase(string $path, string $base): string
    {
        if ($base !== '' && ($path === $base || str_starts_with($path, $base.'/'))) {
            $path = substr($path, strlen($base));
        }

        return '/'.ltrim($path, '/');
    }

    private function match(string $scheme, string $host, int $port, string $path): ?RoutingRoute
    {
        $request = Request::create($scheme.'://'.$host.':'.$port.$path, 'GET');

        foreach (Route::getRoutes()->get('GET') as $route) {
            if (! $route->isFallback && $route->matches($request)) {
                return $route;
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private function handler(RoutingRoute $route): ?array
    {
        $name = (string) $route->getName();

        if (str_starts_with($name, 'feedback-board.')) {
            return null;
        }

        $action = $route->getAction();

        if (($action['uses'] ?? null) instanceof Closure) {
            return $this->located('closure', new \ReflectionFunction($action['uses']));
        }

        if (array_key_exists('livewire_component', $action)) {
            $component = $this->livewireComponent($action['livewire_component']);

            return $component === null ? null : $this->componentHandler($component);
        }

        $uses = $action['uses'] ?? null;

        if (! is_string($uses)) {
            return null;
        }

        [$class, $method] = Str::parseCallback(ltrim($uses, '\\'), '__invoke');

        if ($class === ViewController::class) {
            return $this->viewHandler($route);
        }

        if ($class === 'Filament\Http\PageController') {
            return $this->reactPanelPage($route);
        }

        if (! class_exists($class)) {
            return null;
        }

        if (is_subclass_of($class, \Livewire\Component::class)) {
            return $this->componentHandler($class);
        }

        if ($this->isOwn($class)) {
            return null;
        }

        $handler = ['kind' => 'controller', 'class' => $class];

        if (method_exists($class, $method)) {
            $handler['method'] = $method;
            $handler += $this->location(new \ReflectionMethod($class, $method));
        }

        return $handler;
    }

    private function livewireComponent(mixed $component): ?string
    {
        if (is_object($component)) {
            return $component::class;
        }

        if (! is_string($component)) {
            return null;
        }

        if (class_exists($component)) {
            return $component;
        }

        try {
            $finder = app('livewire.finder');
            $class = method_exists($finder, 'resolveClassComponentClassName')
                ? $finder->resolveClassComponentClassName($component)
                : null;
        } catch (Throwable) {
            return null;
        }

        return is_string($class) && class_exists($class) ? $class : null;
    }

    /** @return array<string, mixed>|null */
    private function componentHandler(string $class): ?array
    {
        if ($this->isOwn($class)) {
            return null;
        }

        $isPage = class_exists(\Filament\Pages\BasePage::class) && is_subclass_of($class, \Filament\Pages\BasePage::class);

        return ['kind' => $isPage ? 'filament' : 'livewire', 'class' => $class]
            + $this->location(new \ReflectionClass($class));
    }

    /**
     * Filament's React panels give all their pages one controller: which page it is, the panel knows.
     *
     * @return array<string, mixed>
     */
    private function reactPanelPage(RoutingRoute $route): array
    {
        $page = app('filament.panels.'.$route->defaults['filamentPanel'])->getPage($route->defaults['filamentPage']);

        return ['kind' => 'filament', 'class' => $page::class] + $this->location(new \ReflectionClass($page));
    }

    /** @return array<string, mixed>|null */
    private function viewHandler(RoutingRoute $route): ?array
    {
        $view = $route->defaults['view'] ?? null;

        if (! is_string($view)) {
            return null;
        }

        $file = $this->relative(app('view')->getFinder()->find($view));

        return $file === null ? null : ['kind' => 'view', 'file' => $file];
    }

    /** @return array<string, mixed>|null */
    private function located(string $kind, \ReflectionFunctionAbstract $reflection): ?array
    {
        $location = $this->location($reflection);

        return $location === [] ? null : ['kind' => $kind] + $location;
    }

    /** @return array{file?: string, line?: int} */
    private function location(\ReflectionClass|\ReflectionFunctionAbstract $reflection): array
    {
        $file = $reflection->getFileName();
        $file = $file === false ? null : $this->relative($file);

        if ($file === null) {
            return [];
        }

        $line = $reflection->getStartLine();

        return $line === false ? ['file' => $file] : ['file' => $file, 'line' => $line];
    }

    private function relative(string $file): ?string
    {
        $real = realpath($file);
        $root = realpath($this->root);

        if ($real === false || $root === false) {
            return null;
        }

        $real = str_replace('\\', '/', $real);
        $root = rtrim(str_replace('\\', '/', $root), '/').'/';

        return str_starts_with($real, $root) ? substr($real, strlen($root)) : null;
    }

    // The package's own test fixtures live under the same vendor namespace.
    private function isOwn(string $class): bool
    {
        return str_starts_with($class, self::OWN_NAMESPACE)
            && ! str_starts_with($class, self::OWN_TESTS_NAMESPACE);
    }
}
