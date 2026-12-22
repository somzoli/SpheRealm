{{-- Field that picks containers or objects in the tree of the directory, see DirectoryTree. --}}
@php
    $statePath = $getStatePath();
    $tree = $getTree();
    $icons = [];
    foreach (['domain', 'ou', 'container', 'user', 'group', 'computer', 'other'] as $type) {
        $icons[$type] = trim(view('filament.ad.icon', ['item' => ['type' => $type, 'disabled' => false]])->render());
    }
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    @if ($tree['error'])
        <p class="text-sm text-danger-600 dark:text-danger-400">{{ $tree['error'] }}</p>
    @else
        <div
            wire:ignore
            wire:key="{{ $getLivewireKey() }}.tree"
            x-data="{
                ...@js($tree),
                icons: @js($icons),
                state: $wire.{{ $applyStateBindingModifiers("\$entangle('{$statePath}')") }},
                step: 200,
                query: '',
                term: '',
                turn: 0,
                busy: false,
                failure: null,
                expanded: {},
                limits: {},
                loaded: {},
                results: {},
                names: {},
                active: null,

                init() {
                    this.known = {}
                    const visit = (node, path) => {
                        this.known[node.key] = { path: [...path, node.id], name: node.name }
                        node.children.forEach((child) => visit(child, [...path, node.id]))
                    }
                    visit(this.root, [])

                    if (this.fixed) {
                        this.fixed.forEach((item) => this.reveal(item.parent))
                        this.loaded = this.group(this.fixed)
                    }
                    this.reveal(this.root.key)
                    if (this.exceptParent && ! this.fixed) this.reveal(this.exceptParent)
                    if (! this.multiple && this.state) this.reveal(this.state.toLowerCase(), false)
                    this.active = this.root.id
                    this.$watch('query', () => this.search())
                    this.$nextTick(() => this.$refs.tree.querySelector('[data-picked]')?.scrollIntoView({ block: 'nearest' }))
                },

                {{-- Open the way to a container, and the container itself. --}}
                reveal(key, itself = true) {
                    const path = this.known[key]?.path ?? []
                    path.slice(0, itself ? undefined : -1).forEach((id) => (this.expanded[id] = true))
                    if (this.picksObjects && ! this.fixed && itself && path.length) this.load(path.at(-1), key)
                },

                {{-- Container => objects. An object of a container that is not in the tree goes to the root. --}}
                group(items) {
                    const groups = {}
                    items.forEach((item) => {
                        this.names[item.key] = item.name
                        const key = this.known[item.parent] ? item.parent : this.root.key
                        ;(groups[key] ??= []).push(item)
                    })
                    return groups
                },

                async call(method, args) {
                    try {
                        const answer = await $wire.callSchemaComponentMethod(@js($getKey()), method, args)
                        this.failure = answer.error
                        return answer.error ? null : answer.items
                    } catch (error) {
                        this.failure = 'The directory did not answer.'
                        return null
                    }
                },

                async load(id, key) {
                    if (this.loaded[key]) return
                    const items = await this.call('getObjectsForJs', { guid: id })
                    if (! items) {
                        this.expanded[id] = false
                        return
                    }
                    items.forEach((item) => (this.names[item.key] = item.name))
                    this.loaded[key] = items
                },

                async search() {
                    const turn = ++this.turn
                    const term = this.query.trim().toLowerCase()
                    const remote = this.picksObjects && ! this.fixed
                    if (term.length < (remote ? 2 : 1)) {
                        this.term = ''
                        this.busy = false
                        return
                    }
                    if (remote) {
                        this.busy = true
                        const items = await this.call('getSearchResultsForJs', { search: term })
                        if (turn !== this.turn) return
                        this.busy = false
                        this.results = this.group(items ?? [])
                    } else if (this.fixed) {
                        this.results = this.group(this.fixed.filter((item) => item.name.toLowerCase().includes(term)))
                    }
                    this.term = term
                },

                {{-- The tree as the list of its visible rows. --}}
                rows() {
                    return this.branch(this.root, 1)
                },

                branch(node, level) {
                    const filtering = this.term !== ''
                    const prune = filtering || this.fixed !== null
                    const open = filtering || !! this.expanded[node.id]
                    const row = {
                        ...node, level, open, folder: true,
                        opens: node.children.length > 0 || this.picksObjects,
                        blocked: this.isBlocked(node.key),
                    }
                    if (! open && ! prune) return [row]

                    const below = node.children.flatMap((child) => this.branch(child, level + 1))
                    if (this.picksObjects) {
                        const items = (filtering ? this.results : this.loaded)[node.key]
                        const limit = this.limits[node.id] ?? this.step
                        const note = (kind, text) => below.push({ id: node.id + kind, node: node.id, level: level + 1, note: kind, name: text })
                        ;(items ?? []).slice(0, limit).forEach((item) => below.push({ ...item, level: level + 1, blocked: this.isBlocked(item.key) }))
                        if (items?.length > limit) note('more', `Show more (${items.length - limit})`)
                        if (! prune && ! items) note('wait', 'Loading…')
                        if (! prune && items && ! below.length) note('none', 'Nothing to select here')
                    }

                    const matches = filtering && ! this.picksObjects && node.name.toLowerCase().includes(this.term)
                    if (prune && ! below.length && ! matches) {
                        return level > 1 ? [] : [{ id: 'nothing', level: 1, note: 'none', name: filtering ? 'Nothing matches the search.' : 'Nothing to select' }]
                    }
                    return open ? [row, ...below] : [row]
                },

                isBlocked(key) {
                    return this.except !== null && (key === this.except || key.endsWith(',' + this.except))
                },

                picked() {
                    return this.multiple ? (this.state ?? []) : this.state ? [this.state] : []
                },

                isPicked(row) {
                    return row.dn !== undefined && this.picked().some((dn) => dn.toLowerCase() === row.key)
                },

                isPickable(row) {
                    return ! row.note && ! row.blocked && (! this.picksObjects || ! row.folder)
                },

                label(dn) {
                    const key = dn.toLowerCase()
                    return this.known[key]?.name ?? this.names[key] ?? dn
                },

                toggle(row) {
                    if (this.term !== '') return
                    this.expanded[row.id] = ! row.open
                    if (this.expanded[row.id] && this.picksObjects && ! this.fixed) this.load(row.id, row.key)
                },

                press(row) {
                    this.active = row.id
                    if (row.note === 'more') this.limits[row.node] = (this.limits[row.node] ?? this.step) + this.step
                    else if (row.folder && this.picksObjects) this.toggle(row)
                    else if (this.isPickable(row)) this.pick(row)
                },

                pick(row) {
                    if (! this.multiple) this.state = row.dn
                    else if (this.isPicked(row)) this.drop(row.dn)
                    else this.state = [...this.picked(), row.dn]
                },

                drop(dn) {
                    this.state = this.picked().filter((other) => other.toLowerCase() !== dn.toLowerCase())
                },

                move(event) {
                    const rows = this.rows()
                    const at = Math.max(0, rows.findIndex((row) => row.id === this.active))
                    const row = rows[at]
                    const parent = () => rows.slice(0, at).findLastIndex((other) => other.level < row.level)
                    let to = null
                    switch (event.key) {
                        case 'ArrowDown': to = at + 1; break
                        case 'ArrowUp': to = at - 1; break
                        case 'Home': to = 0; break
                        case 'End': to = rows.length - 1; break
                        case 'ArrowRight': row.opens && ! row.open ? this.toggle(row) : (to = row.opens ? at + 1 : at); break
                        case 'ArrowLeft': row.opens && row.open && this.term === '' ? this.toggle(row) : (to = parent()); break
                        case 'Enter': case ' ': this.press(row); break
                        default: return
                    }
                    event.preventDefault()
                    if (to === null || ! rows[to]) return
                    this.active = rows[to].id
                    this.$nextTick(() => this.$refs.tree.querySelector('[tabindex=\'0\']')?.focus())
                },
            }"
            class="rounded-lg bg-white shadow-sm ring-1 ring-gray-950/10 dark:bg-white/5 dark:ring-white/20"
        >
            <div class="flex items-center gap-2 border-b border-gray-200 px-3 dark:border-white/10">
                <x-filament::icon icon="heroicon-m-magnifying-glass" class="h-5 w-5 shrink-0 text-gray-400" />
                <input
                    type="search"
                    x-model.debounce.400ms="query"
                    x-on:keydown.enter.prevent
                    placeholder="Search"
                    aria-label="Search: {{ $getLabel() }}"
                    autocomplete="off"
                    class="min-w-0 flex-1 border-0 bg-transparent py-1.5 text-sm outline-none focus:ring-0"
                />
                <x-filament::loading-indicator x-cloak x-show="busy" class="h-5 w-5 shrink-0 text-gray-400" />
            </div>

            <ul
                x-ref="tree"
                role="tree"
                aria-label="{{ $getLabel() }}"
                @if ($isMultiple()) aria-multiselectable="true" @endif
                x-on:keydown="move($event)"
                class="max-h-64 overflow-auto p-1"
            >
                <template x-for="(row, index) in rows()" :key="row.id">
                    <li
                        role="treeitem"
                        x-bind:aria-level="row.level"
                        x-bind:aria-expanded="row.opens ? String(row.open) : null"
                        x-bind:aria-selected="isPickable(row) ? String(isPicked(row)) : null"
                        x-bind:aria-disabled="row.blocked ? 'true' : null"
                        x-bind:data-picked="isPicked(row) ? '' : null"
                        x-bind:tabindex="row.id === active || (index === 0 && ! rows().some((other) => other.id === active)) ? 0 : -1"
                        x-bind:title="row.dn"
                        x-bind:style="`padding-inline-start: ${(row.level - 1) * 1.25}rem`"
                        x-on:click="press(row)"
                        x-bind:class="{
                            'bg-gray-100 font-semibold dark:bg-white/10': isPicked(row),
                            'hover:bg-gray-50 dark:hover:bg-white/5': ! isPicked(row) && ! row.blocked && row.note !== 'none' && row.note !== 'wait',
                            'cursor-pointer': isPickable(row) || (row.folder && picksObjects) || row.note === 'more',
                            'opacity-50': row.blocked || row.disabled,
                            'text-gray-500 dark:text-gray-400': row.note,
                        }"
                        class="flex items-center gap-1 rounded-lg pe-2 text-sm"
                    >
                        <span class="flex w-6 shrink-0 justify-center" x-on:click.stop="active = row.id; row.opens && toggle(row)">
                            <span x-show="row.opens" x-bind:class="{ 'rotate-90': row.open }" class="p-1 transition">
                                <x-filament::icon icon="heroicon-m-chevron-right" class="h-4 w-4 text-gray-400" />
                            </span>
                        </span>
                        <span x-show="! row.note" x-html="icons[row.type] ?? icons.other" class="shrink-0"></span>
                        <span x-text="row.name" class="min-w-0 flex-1 truncate py-1.5 ps-1"></span>
                        <span x-show="isPicked(row)" class="shrink-0">
                            <x-filament::icon icon="heroicon-m-check" class="h-5 w-5 text-primary-600 dark:text-primary-400" />
                        </span>
                    </li>
                </template>
            </ul>

            <p x-cloak x-show="failure" x-text="failure" role="alert" class="px-3 pb-2 text-sm text-danger-600 dark:text-danger-400"></p>

            <div x-cloak x-show="picked().length" class="flex max-h-24 flex-wrap gap-1.5 overflow-auto border-t border-gray-200 px-3 py-2 text-sm dark:border-white/10">
                @if ($isMultiple())
                    <template x-for="dn in picked()" :key="dn">
                        <span x-bind:title="dn" class="inline-flex max-w-full items-center gap-1 rounded-md bg-gray-100 py-0.5 ps-2 pe-1 dark:bg-white/10">
                            <span x-text="label(dn)" class="truncate"></span>
                            <button type="button" x-on:click="drop(dn)" x-bind:aria-label="'Remove ' + label(dn)" class="shrink-0 text-gray-400 hover:text-gray-600 dark:hover:text-gray-200">
                                <x-filament::icon icon="heroicon-m-x-mark" class="h-4 w-4" />
                            </button>
                        </span>
                    </template>
                @else
                    <span x-text="state" class="break-all text-gray-500 dark:text-gray-400"></span>
                @endif
            </div>
        </div>
    @endif
</x-dynamic-component>
