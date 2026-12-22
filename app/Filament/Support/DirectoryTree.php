<?php

namespace App\Filament\Support;

use App\Services\ActiveDirectory;
use Closure;
use Filament\Forms\Components\Field;
use Filament\Support\Components\Attributes\ExposedLivewireMethod;
use Livewire\Attributes\Renderless;
use Throwable;

/**
 * Picks objects in the tree of the directory. The state is a DN, or a list of DNs with multiple().
 *
 * Without objects() the containers themselves can be picked. With it the containers only
 * lead to the objects, which are read when a container is opened.
 */
class DirectoryTree extends Field
{
    protected string $view = 'filament.ad.tree';

    /** @var array<string> */
    protected array $types = [];

    protected bool $multiple = false;

    protected ?Closure $among = null;

    protected string | Closure | null $except = null;

    /** @param  array<string>  $types  any of user, group, computer */
    public function objects(array $types): static
    {
        $this->types = $types;

        return $this;
    }

    public function multiple(): static
    {
        $this->multiple = true;
        $this->default([]);

        return $this;
    }

    /** Offer only these objects: a list of summaries of ActiveDirectory. */
    public function among(Closure $objects): static
    {
        $this->among = $objects;

        return $this;
    }

    /** DN of an object that cannot be picked, neither can anything in it. The tree opens at its place. */
    public function except(string | Closure | null $dn): static
    {
        $this->except = $dn;

        return $this;
    }

    public function isMultiple(): bool
    {
        return $this->multiple;
    }

    /** Everything the view needs to draw the tree. */
    public function getTree(): array
    {
        try {
            $except = $this->evaluate($this->except);

            return [
                'error' => null,
                'root' => $this->node($this->directory()->tree()),
                'picksObjects' => $this->types !== [],
                'multiple' => $this->multiple,
                'fixed' => $this->among ? $this->items($this->evaluate($this->among)) : null,
                'except' => $except === null ? null : mb_strtolower($except),
                'exceptParent' => $except === null ? null : mb_strtolower(ActiveDirectory::splitDn($except)[1]),
            ];
        } catch (Throwable $e) {
            report($e);

            return ['error' => ActiveDirectory::explain($e)];
        }
    }

    /** Objects directly in a container. */
    #[ExposedLivewireMethod]
    #[Renderless]
    public function getObjectsForJs(string $guid): array
    {
        return $this->answer(fn () => $this->directory()->children($guid));
    }

    /** Matching objects of the whole domain. */
    #[ExposedLivewireMethod]
    #[Renderless]
    public function getSearchResultsForJs(string $search): array
    {
        return $this->answer(fn () => $this->directory()->search($search, types: $this->types));
    }

    private function answer(Closure $objects): array
    {
        try {
            return ['error' => null, 'items' => $this->items($objects())];
        } catch (Throwable $e) {
            report($e);

            return ['error' => ActiveDirectory::explain($e), 'items' => []];
        }
    }

    private function directory(): ActiveDirectory
    {
        return app(ActiveDirectory::class);
    }

    private function node(array $node): array
    {
        return [
            'id' => $node['guid'],
            'dn' => $node['dn'],
            'key' => mb_strtolower($node['dn']),
            'name' => $node['name'],
            'type' => $node['type'],
            'children' => array_map($this->node(...), $node['children']),
        ];
    }

    private function items(array $objects): array
    {
        return collect($objects)
            ->filter(fn (array $object) => in_array($object['type'], $this->types))
            ->map(fn (array $object) => [
                'id' => $object['guid'],
                'dn' => $object['dn'],
                'key' => mb_strtolower($object['dn']),
                'parent' => mb_strtolower(ActiveDirectory::splitDn($object['dn'])[1]),
                'name' => $object['account'] && $object['account'] !== $object['name']
                    ? "{$object['name']} ({$object['account']})"
                    : $object['name'],
                'type' => $object['type'],
                'disabled' => (bool) $object['disabled'],
            ])
            ->values()
            ->all();
    }
}
