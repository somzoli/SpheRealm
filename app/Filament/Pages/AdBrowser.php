<?php

namespace App\Filament\Pages;

use App\Filament\Support\AdActions;
use App\Services\ActiveDirectory;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Livewire\Attributes\Url;
use Throwable;

class AdBrowser extends Page
{
    private const PER_PAGE = 50;

    protected static string | \BackedEnum | null $navigationIcon = 'heroicon-o-rectangle-group';

    protected static string | \UnitEnum | null $navigationGroup = 'Domain';

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'AD Browser';

    protected static ?string $title = 'AD Browser';

    protected string $view = 'filament.pages.ad-browser';

    /** GUID of the opened container; empty is the root of the domain. */
    #[Url]
    public string $selected = '';

    /** @var array<string, bool> */
    public array $expanded = [];

    public string $search = '';

    public int $listPage = 1;

    public static function canAccess(): bool
    {
        // "View:AdBrowser" is the permission Shield generates for this page.
        return AdActions::canManage() || (bool) auth()->user()?->can('View:AdBrowser');
    }

    public function boot(): void
    {
        // Livewire updates do not pass through the page's mount time check.
        abort_unless(static::canAccess(), 403);
    }

    public function select(string $guid): void
    {
        $this->selected = $guid;
        $this->search = '';
        $this->listPage = 1;
    }

    public function toggle(string $guid): void
    {
        $this->expanded[$guid] = ! ($this->expanded[$guid] ?? false);
    }

    public function updatedSearch(): void
    {
        $this->listPage = 1;
    }

    public function reload(): void
    {
        app(ActiveDirectory::class)->flush();
    }

    protected function getViewData(): array
    {
        $ad = app(ActiveDirectory::class);

        try {
            $tree = $ad->tree();
            // The path to a container that no longer exists is empty: fall back to the root.
            $path = $this->path($tree, $this->selected) ?: [$tree];
            $current = end($path);
            foreach (array_slice($path, 0, -1) as $ancestor) {
                $this->expanded[$ancestor['guid']] ??= true;
            }
            $this->expanded[$tree['guid']] ??= true;

            $searching = mb_strlen(trim($this->search)) >= 2;
            $items = $searching ? $ad->search($this->search) : $ad->children($current['guid']);
        } catch (Throwable $e) {
            report($e);

            return ['error' => ActiveDirectory::explain($e)];
        }

        $pages = max(1, (int) ceil(count($items) / self::PER_PAGE));
        $this->listPage = min(max(1, $this->listPage), $pages);

        return [
            'error' => null,
            'tree' => $tree,
            'path' => $path,
            'current' => $current,
            'searching' => $searching,
            'total' => count($items),
            'pages' => $pages,
            'items' => array_slice($items, ($this->listPage - 1) * self::PER_PAGE, self::PER_PAGE),
        ];
    }

    /** Nodes from the root to the given container. */
    private function path(array $node, string $guid): array
    {
        if ($node['guid'] === $guid) {
            return [$node];
        }
        foreach ($node['children'] as $child) {
            if ($path = $this->path($child, $guid)) {
                return [$node, ...$path];
            }
        }

        return [];
    }

    /** Operations offered for an object, as action names of this page. */
    public function menu(array $item): array
    {
        $manage = [];
        if (AdActions::canManage()) {
            $state = $item['disabled'] ? 'enable' : 'disable';
            $manage = match ($item['type']) {
                'user' => ['editUser', 'resetPassword', 'photo', ...($item['locked'] ? ['unlock'] : []), $state, 'groups', 'rename', 'move'],
                'group' => ['editGroup', 'members', 'groups', 'rename', 'move'],
                'computer' => ['editComputer', 'resetComputer', $state, 'groups', 'move'],
                'ou' => ['editDescription', 'rename', 'move'],
                'contact' => ['editDescription', 'groups', 'rename', 'move'],
                default => ['editDescription'],
            };
            if ($item['critical']) {
                $manage = array_diff($manage, ['rename', 'move']);
            }
        }
        $delete = $manage && ! $item['critical'] && ! in_array($item['type'], ['domain', 'container']);

        return array_map(
            fn (string $name) => $this->getAction($name),
            [...$manage, 'details', ...($delete ? ['delete'] : [])],
        );
    }

    /** @return array<Action> */
    public function createMenu(): array
    {
        return AdActions::canManage()
            ? array_map(fn (string $name) => $this->getAction($name), ['createUser', 'createGroup', 'createOu', 'createComputer'])
            : [];
    }

    private function ad(): AdActions
    {
        return new AdActions;
    }

    public function createUserAction(): Action
    {
        return $this->ad()->createUser();
    }

    public function createGroupAction(): Action
    {
        return $this->ad()->createGroup();
    }

    public function createOuAction(): Action
    {
        return $this->ad()->createOu();
    }

    public function createComputerAction(): Action
    {
        return $this->ad()->createComputer();
    }

    public function editUserAction(): Action
    {
        return $this->ad()->editUser();
    }

    public function photoAction(): Action
    {
        return $this->ad()->photo();
    }

    public function editGroupAction(): Action
    {
        return $this->ad()->editGroup();
    }

    public function editComputerAction(): Action
    {
        return $this->ad()->editComputer();
    }

    public function editDescriptionAction(): Action
    {
        return $this->ad()->editDescription();
    }

    public function renameAction(): Action
    {
        return $this->ad()->rename();
    }

    public function moveAction(): Action
    {
        return $this->ad()->move();
    }

    public function membersAction(): Action
    {
        return $this->ad()->members();
    }

    public function groupsAction(): Action
    {
        return $this->ad()->groups();
    }

    public function resetPasswordAction(): Action
    {
        return $this->ad()->resetPassword();
    }

    public function unlockAction(): Action
    {
        return $this->ad()->unlock();
    }

    public function enableAction(): Action
    {
        return $this->ad()->enable();
    }

    public function disableAction(): Action
    {
        return $this->ad()->disable();
    }

    public function resetComputerAction(): Action
    {
        return $this->ad()->resetComputer();
    }

    public function detailsAction(): Action
    {
        return $this->ad()->details();
    }

    public function deleteAction(): Action
    {
        return $this->ad()->delete();
    }
}
