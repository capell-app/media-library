<div
    x-data="{
        selected: $wire.entangle('selected'),
        multiple: @js($isMultiple),
        isSelected(id) {
            return this.selected.some((item) => item.id == id)
        },
        toggle(file) {
            if (this.isSelected(file.id)) {
                this.remove(file.id)

                return
            }

            this.selected = this.multiple ? [...this.selected, file] : [file]
        },
        remove(id) {
            this.selected = this.selected.filter((item) => item.id != id)
        },
    }"
    class="curator-panel"
>
    <div class="curator-panel-toolbar">
        <h2>{{ __('capell-media-library::package.window.heading') }}</h2>
        <div>
            <x-filament::input.wrapper
                prefix-icon="heroicon-m-magnifying-glass"
                wire:target="search"
            >
                <x-filament::input
                    type="search"
                    :placeholder="__('capell-media-library::package.window.search')"
                    :aria-label="__('capell-media-library::package.window.search')"
                    wire:model.live.debounce.500ms="search"
                />
            </x-filament::input.wrapper>
        </div>
        <x-filament::icon-button
            x-on:click="close()"
            icon="heroicon-o-x-mark"
            color="gray"
            :label="__('capell-media-library::package.window.close')"
        />
    </div>

    <div>
        <div class="curator-panel-gallery">
            @if (count($breadcrumbs ?? []) > 1)
                <ul class="curator-panel-folders">
                    @foreach ($breadcrumbs as $breadcrumb)
                        <li wire:key="breadcrumb-{{ $breadcrumb['path'] }}">
                            @if ($loop->last)
                                <span aria-current="true">
                                    {{ $breadcrumb['label'] }}
                                </span>
                            @else
                                <button
                                    type="button"
                                    wire:click="handleDirectoryChange(@js($breadcrumb['path']))"
                                >
                                    {{ $loop->first ? __('capell-media-library::package.window.heading') : $breadcrumb['label'] }}
                                </button>
                                <span aria-hidden="true">/</span>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif

            <p
                class="curator-panel-loading"
                role="status"
                wire:loading.delay.flex
                wire:target="search, loadMoreFiles, handleDirectoryChange"
            >
                <x-filament::loading-indicator />
                {{ __('capell-media-library::package.window.loading') }}
            </p>

            @if (blank($files) && blank($subDirectories))
                <div class="curator-panel-empty">
                    @if (filled(trim($search)))
                        <p>
                            {{ __('capell-media-library::package.window.nothing_found', ['search' => $search]) }}
                        </p>
                        <x-filament::button
                            color="gray"
                            wire:click="$set('search', '')"
                        >
                            {{ __('capell-media-library::package.window.clear_search') }}
                        </x-filament::button>
                    @elseif (count($breadcrumbs ?? []) > 1)
                        <p>
                            {{ __('capell-media-library::package.window.folder_empty') }}
                        </p>
                    @else
                        <p>
                            {{ __('capell-media-library::package.window.empty') }}
                        </p>
                        @if ($canUpload)
                            <p>
                                {{ __('capell-media-library::package.window.empty_help') }}
                            </p>
                            <x-filament::button
                                icon="heroicon-m-arrow-up-tray"
                                data-upload-first
                                x-on:click="$root.querySelector('.curator-panel-sidebar input[type=file]')?.click()"
                            >
                                {{ __('capell-media-library::package.window.upload') }}
                            </x-filament::button>
                        @endif
                    @endif
                </div>
            @else
                <ul class="curator-picker-grid">
                    @if (blank(trim($search)))
                        @foreach ($subDirectories ?? [] as $folder)
                            <li wire:key="dir-{{ $folder['path'] }}">
                                <button
                                    type="button"
                                    class="curator-panel-folder"
                                    wire:click="handleDirectoryChange(@js($folder['path']))"
                                >
                                    <x-filament::icon
                                        icon="heroicon-o-folder"
                                    />
                                    <span>{{ $folder['label'] }}</span>
                                </button>
                            </li>
                        @endforeach
                    @endif

                    @foreach ($files as $file)
                        <li
                            wire:key="media-{{ $file['id'] }}"
                            class="group"
                        >
                            <button
                                type="button"
                                aria-label="{{ $file['pretty_name'] }}"
                                x-on:click="toggle(@js($file))"
                                x-bind:aria-pressed="isSelected(@js((string) $file['id'])).toString()"
                                x-data="{ broken: false }"
                                x-bind:class="{ 'curator-panel-broken': broken }"
                            >
                                @if (curator()->isPreviewable($file['ext']))
                                    <img
                                        src="{{ $file['thumbnail_url'] }}"
                                        alt=""
                                        loading="lazy"
                                        width="200"
                                        height="200"
                                        x-on:error="broken = true"
                                        x-show="! broken"
                                    />
                                @else
                                    <x-filament::icon
                                        icon="heroicon-o-document"
                                    />
                                @endif
                                <x-filament::icon
                                    icon="heroicon-m-check-circle"
                                    class="curator-panel-check"
                                />
                                <span class="curator-panel-name">
                                    {{ $file['pretty_name'] }}
                                </span>
                            </button>

                            <div>
                                <x-filament-actions::group
                                    :actions="[
                                        ($this->viewItemAction)(['item' => $file]),
                                        ($this->downloadItemAction)(['item' => $file]),
                                        ($this->editItemAction)(['item' => $file]),
                                        ($this->destroyItemAction)(['item' => $file]),
                                    ]"
                                    color="gray"
                                    dropdown-placement="bottom-end"
                                />
                            </div>
                        </li>
                    @endforeach
                </ul>

                @if ($currentPage < $lastPage)
                    <div class="curator-panel-more">
                        <x-filament::button
                            color="gray"
                            wire:click="loadMoreFiles"
                            wire:target="loadMoreFiles"
                        >
                            {{ __('capell-media-library::package.window.show_more') }}
                        </x-filament::button>
                    </div>
                @endif
            @endif
        </div>

        @if ($canUpload)
            <div class="curator-panel-sidebar">
                <h3>{{ __('capell-media-library::package.window.upload') }}</h3>
                {{ $this->form }}
                @if ($this->addFilesAction->isVisible())
                    <div class="curator-panel-upload-actions">
                        {{ $this->addInsertFilesAction }} {{ $this->addFilesAction }}
                    </div>
                @endif
            </div>
        @endif
    </div>

    <div
        class="curator-panel-controls"
        x-show="selected.length > 0"
        x-cloak
    >
        <ul
            aria-label="{{ __('capell-media-library::package.window.selected') }}"
        >
            <template
                x-for="file in selected"
                x-bind:key="file.id"
            >
                <li>
                    <img
                        x-bind:src="file.thumbnail_url ?? file.url"
                        x-bind:alt="file.pretty_name"
                    />
                </li>
            </template>
        </ul>
        <x-filament::button
            color="gray"
            x-on:click="selected = []"
        >
            {{ __('capell-media-library::package.window.clear_selection') }}
        </x-filament::button>
        {{ $this->insertMedia }}
    </div>

    <x-filament-actions::modals />
</div>
