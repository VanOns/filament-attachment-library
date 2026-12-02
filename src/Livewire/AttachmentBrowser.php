<?php

namespace VanOns\FilamentAttachmentLibrary\Livewire;

use Filament\Actions\Action;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use League\Flysystem\PathTraversalDetected;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Session;
use Livewire\Component;
use Livewire\WithPagination;
use VanOns\FilamentAttachmentLibrary\Actions\CreateDirectoryAction;
use VanOns\FilamentAttachmentLibrary\Actions\DeleteAttachmentAction;
use VanOns\FilamentAttachmentLibrary\Actions\DeleteDirectoryAction;
use VanOns\FilamentAttachmentLibrary\Actions\EditAttachmentAction;
use VanOns\FilamentAttachmentLibrary\Actions\MoveAttachmentAction;
use VanOns\FilamentAttachmentLibrary\Actions\OpenAttachmentAction;
use VanOns\FilamentAttachmentLibrary\Actions\RenameDirectoryAction;
use VanOns\FilamentAttachmentLibrary\Actions\ReplaceAttachmentAction;
use VanOns\FilamentAttachmentLibrary\Concerns\DispatchesToScope;
use VanOns\FilamentAttachmentLibrary\Concerns\HandlesDroppedFiles;
use VanOns\FilamentAttachmentLibrary\Concerns\InteractsWithActionsUsingAlpineJS;
use VanOns\FilamentAttachmentLibrary\Enums\Layout;
use VanOns\FilamentAttachmentLibrary\Rules\MatchesFileFilter;
use VanOns\FilamentAttachmentLibrary\Support\Path;
use VanOns\FilamentAttachmentLibrary\ViewModels\AttachmentViewModel;
use VanOns\FilamentAttachmentLibrary\ViewModels\DirectoryViewModel;
use VanOns\LaravelAttachmentLibrary\DataTransferObjects\Directory;
use VanOns\LaravelAttachmentLibrary\Facades\AttachmentManager;
use VanOns\LaravelAttachmentLibrary\Models\Attachment;

class AttachmentBrowser extends Component implements HasActions, HasForms
{
    use DispatchesToScope;
    use HandlesDroppedFiles;
    use InteractsWithActionsUsingAlpineJS;
    use InteractsWithForms;
    use WithPagination;

    /**
     * Locked: the base path is derived server-side and is the tenancy boundary when configured
     * as a per-tenant prefix — a tampered value would expose another tenant's directories.
     */
    #[Locked]
    public ?string $basePath = null;

    /**
     * Whether browser state (path, sort, filters, page) is synced to the URL's query string.
     * The page browser tracks; the modal instance must not — two instances tracking the same
     * params fight over the query string and the hidden modal hydrates on every history pop.
     */
    #[Locked]
    public bool $trackUrl = true;

    public ?string $currentPath = null;

    /**
     * Display preferences persist per user session; shared by the page and modal instances.
     */
    #[Session]
    public string $sortBy = 'created_at_desc';

    #[Session]
    public int $pageSize = 25;

    #[Session]
    public Layout $layout = Layout::GRID;

    public string $search = '';

    public ?string $mime = null;

    /**
     * @var array<int, string>
     */
    public array $extensions = [];

    public bool $disableMimeFilter = false;

    public bool $multiple = false;

    public array $selected = [];

    public bool $disabled = false;

    public ?string $statePath = null;

    protected $listeners = [
        'refresh-attachments' => '$refresh',
    ];

    public const SORTABLE_FIELDS = [
        'name',
        'created_at',
        'updated_at',
    ];

    public const PAGE_SIZES = [5, 10, 25, 50, 100];

    public const FILTERABLE_FILE_TYPES = [
        'all' => '',
        'image' => 'image/*',
        'audio' => 'audio/*',
        'video' => 'video/*',
        'pdf' => 'application/pdf',
    ];

    /**
     * Conditional replacement for #[Url(history: true)] attributes — the modal
     * instance opts out via trackUrl. Nullability is inferred from the typehints.
     *
     * @return array<string, array{history: bool}>
     */
    protected function queryString(): array
    {
        if (!$this->trackUrl) {
            return [];
        }

        return [
            'currentPath' => ['history' => true],
            'sortBy' => ['history' => true],
            'pageSize' => ['history' => true],
            'layout' => ['history' => true],
            'mime' => ['history' => true],
        ];
    }

    /**
     * Override of the WithPagination trait hook: keep ?page out of the URL for the modal instance.
     */
    public function queryStringHandlesPagination(): array
    {
        if (!$this->trackUrl) {
            return [];
        }

        return collect($this->paginators)->mapWithKeys(function ($page, $pageName) {
            return ['paginators.' . $pageName => ['history' => true, 'as' => $pageName, 'keep' => false]];
        })->toArray();
    }

    public function render(): View
    {
        $this->currentPath = $this->normalizePath($this->currentPath);

        $attachments = $this->getAttachments();
        $directories = $this->getDirectories();

        return view('filament-attachment-library::livewire.attachment-browser', compact('attachments', 'directories'));
    }

    public function mount(): void
    {
        if (!in_array($this->pageSize, self::PAGE_SIZES)) {
            $this->pageSize = 1;
        }

        if (!in_array($this->layout, Layout::cases())) {
            $this->layout = Layout::GRID;
        }

        [$sortColumn, $sortDirection] = $this->resolveSort();
        $sortBy = "{$sortColumn}_{$sortDirection}";

        if ($sortBy !== $this->sortBy) {
            $this->sortBy = $sortBy;
        }

        // When lazy-loaded, mount() runs on the deferred load request; announce readiness so the
        // modal wrapper can replay an open-attachment-modal payload dispatched before the load.
        $this->dispatch('attachment-browser-loaded', scope: $this->scope);
    }

    public function createDirectoryAction(): Action
    {
        return CreateDirectoryAction::make('createDirectory')
            ->setCurrentPath($this->getCurrentPath())
            ->setHasBasePath((bool) $this->basePath);
    }

    public function deleteDirectoryAction(): Action
    {
        return DeleteDirectoryAction::make('renameDirectory');
    }

    public function renameDirectoryAction(): Action
    {
        return RenameDirectoryAction::make('renameDirectory')
            ->setCurrentPath($this->getCurrentPath());
    }

    public function deleteAttachmentAction(): Action
    {
        return DeleteAttachmentAction::make('deleteAttachment');
    }

    public function openAttachmentAction(): Action
    {
        return OpenAttachmentAction::make('openAttachment');
    }

    public function editAttachmentAction(): Action
    {
        return EditAttachmentAction::make('editAttributeAttachmentAction')
            ->setCurrentPath($this->getCurrentPath());
    }

    public function moveAttachmentAction(): Action
    {
        return MoveAttachmentAction::make('moveAttachment')->setBasePath($this->basePath);
    }

    public function replaceAttachmentAction(): Action
    {
        return ReplaceAttachmentAction::make('replaceAttachment')
            ->setCurrentPath($this->getCurrentPath());
    }

    protected function getCurrentPath(): ?string
    {
        $currentPath = $this->normalizePath($this->currentPath);

        return implode('/', array_filter([$this->basePath, $currentPath])) ?: null;
    }

    protected function droppedFilesPath(): ?string
    {
        return $this->getCurrentPath();
    }

    protected function droppedFileRules(): array
    {
        return [new MatchesFileFilter($this->mime, $this->extensions)];
    }

    protected function handleUploadedDrop(Attachment $attachment): void
    {
        $this->selectAttachment($attachment->id);
    }

    protected function dropsDisabled(): bool
    {
        return $this->disabled;
    }

    public function selectAttachment(int|string $id): void
    {
        if ($this->disabled) {
            return;
        }

        if (in_array($id, $this->selected)) {
            $this->selected = collect($this->selected)->filter(fn ($item) => $item !== $id)->values()->toArray();
            $this->highlight(null);
            return;
        }

        $this->selected = match ($this->multiple) {
            true => collect($this->selected)->push($id)->unique()->values()->toArray(),
            false => [$id],
        };

        $this->highlight($id);
    }

    /**
     * Refresh the info sidebar for the clicked attachment. The selection ring itself is driven
     * client-side (Alpine `attachmentSelection`); this only handles the sidebar highlight, while
     * the entangled `selected` array rides along on the same commit to keep the server in sync.
     */
    public function highlight(?int $id): void
    {
        $this->dispatchToScope('highlight-attachment', $id);
    }

    /**
     * Set current path.
     */
    #[On('open-path')]
    public function openPath(?string $path): void
    {
        $resolved = Str::startsWith($path, $this->basePath)
            ? trim(Str::after($path, $this->basePath), '/')
            : $path;

        $this->currentPath = $this->normalizePath($resolved);

        $this->resetPage();

        $this->highlight(null);
    }

    #[On('set-mime')]
    public function setMime(?string $mime): void
    {
        $this->mime = $mime;

        // updatingMime() only fires for client-side updates, not this event path.
        $this->resetPage();
    }

    /**
     * Reset page on search query update.
     */
    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    /**
     * Reset page on mime filter update.
     */
    public function updatingMime(): void
    {
        $this->resetPage();
    }

    /**
     * Reset page on page size update — the current page may not exist at the new size.
     */
    public function updatingPageSize(): void
    {
        $this->resetPage();
    }

    /**
     * Normalize path to ensure empty strings are treated as null (root directory).
     */
    public function normalizePath(?string $path): ?string
    {
        return Path::sanitize($path);
    }

    /**
     * Return current path in parts (breadcrumbs).
     */
    #[Computed]
    public function breadcrumbs(): array
    {
        $crumbs = array_filter(explode('/', $this->currentPath ?? ''));
        $breadcrumbs = [];

        foreach ($crumbs as $index => $crumb) {
            $pathToCrumb = implode('/', array_slice($crumbs, 0, $index + 1));
            $breadcrumbs[$pathToCrumb] = $crumb;
        }

        return $breadcrumbs;
    }

    /**
     * Whitelists $sortBy against SORTABLE_FIELDS before it ever reaches a query —
     * $sortBy is user-controlled (session + URL), so an unvalidated column/direction
     * here is a SQL injection vector via orderBy() in getAttachments().
     *
     * @return array{0: string, 1: 'asc'|'desc'}
     */
    private function resolveSort(): array
    {
        $column = Str::beforeLast($this->sortBy, '_');
        $direction = Str::afterLast($this->sortBy, '_');

        if (!in_array($column, self::SORTABLE_FIELDS, true) || !in_array($direction, ['asc', 'desc'], true)) {
            return ['created_at', 'desc'];
        }

        return [$column, $direction];
    }

    private function getDirectories(): Collection
    {
        [$sortColumn, $sortDirection] = $this->resolveSort();

        try {
            $directories = AttachmentManager::directories($this->getCurrentPath());
        } catch (PathTraversalDetected) {
            Notification::make()
                ->title(__('filament-attachment-library::validation.invalid_path'))
                ->danger()
                ->send();

            return collect();
        }

        return $directories
            ->when($this->search, function (Collection $collection) {
                return $collection->filter(fn (Directory $directory) => str_contains(strtolower($directory->name), strtolower($this->search)));
            })
            ->when(!$this->search, function (Collection $collection) {
                return $collection->filter(fn (Directory $directory) => $directory->path === $this->getCurrentPath());
            })
            ->when($sortColumn === 'name', function (Collection $collection) use ($sortDirection) {
                return $sortDirection === 'desc'
                    ? $collection->sortByDesc('name')
                    : $collection->sortBy('name');
            })->map(fn (Directory $directory) => new DirectoryViewModel($directory));
    }

    /**
     * @return LengthAwarePaginator<int, AttachmentViewModel>
     */
    private function getAttachments(): LengthAwarePaginator
    {
        [$sortColumn, $sortDirection] = $this->resolveSort();

        // The id breaks ties, so attachments with the same value keep their order across pages.
        $attachments = $this->attachmentsQuery()
            ->with('poster')
            ->orderBy($sortColumn, $sortDirection)
            ->orderBy('id', $sortDirection)
            ->paginate($this->pageSize);

        $collection = $attachments->getCollection()
            ->map(fn (Attachment $attachment) => new AttachmentViewModel($attachment));

        /** @var LengthAwarePaginator<int, AttachmentViewModel> $attachments */
        $attachments->setCollection($collection);

        return $attachments;
    }

    /**
     * The attachments the browser lists, before sorting and paging.
     *
     * @return Builder<Attachment>
     */
    private function attachmentsQuery(): Builder
    {
        return Attachment::query()
            ->when($this->search, function (Builder $query) {
                $query->where('name', 'like', '%' . $this->search . '%');
            })
            ->when(!$this->search, function (Builder $query) {
                $query->where('path', $this->getCurrentPath());
            })
            ->when($this->mime, function (Builder $query) {
                $query->where('mime_type', 'like', str_replace('*', '%', $this->mime));
            })
            ->when($this->extensions, function (Builder $query) {
                $query->whereIn(DB::raw('lower(extension)'), $this->extensions);
            });
    }

    /**
     * Open the directory of the given attachment, on the page that lists it. An attachment outside
     * the base path leaves the browser where it is.
     */
    private function openDirectoryOf(int $id): void
    {
        $attachment = Attachment::find($id);
        $path = Path::sanitize($attachment?->path);
        $basePath = Path::sanitize($this->basePath);

        if (!$attachment || ($basePath && $path !== $basePath && !Str::startsWith((string) $path, "{$basePath}/"))) {
            return;
        }

        $this->currentPath = $this->normalizePath($basePath ? Str::after((string) $path, $basePath) : $path);

        [$sortColumn, $sortDirection] = $this->resolveSort();
        $operator = $sortDirection === 'asc' ? '<' : '>';
        $value = $attachment->getAttribute($sortColumn);

        $listedBefore = $this->attachmentsQuery()
            ->where(fn (Builder $query) => $query
                ->where($sortColumn, $operator, $value)
                ->orWhere(fn (Builder $query) => $query->where($sortColumn, $value)->where('id', $operator, $attachment->id)))
            ->count();

        $this->setPage(intdiv($listedBefore, $this->pageSize) + 1);
    }


    #[On('close-modal')]
    public function closeModal(?string $id = null, bool $save = false): void
    {
        // Filament dispatches close-modal for every modal on the page (e.g. the edit/move/replace
        // action modals and the other browser levels); only react to this browser's own modal.
        if ($id !== $this->scope) {
            return;
        }

        if ($save) {
            $selected = match ($this->multiple) {
                true => $this->selected,
                false => $this->selected[0] ?? null,
            };

            // Fire a dynamic event name based on the statePath so only the correct listener picks it up
            $this->dispatch('attachments-selected-' . md5($this->statePath), statePath: $this->statePath, selected: $selected);
        }
    }

    /**
     * Reset the browser for its next open. The modal wrapper (`attachmentModalBuffer`) dispatches this
     * once the modal is hidden, so the reset doesn't show while the modal fades out.
     */
    #[On('attachment-modal-hidden.{scope}')]
    public function resetBrowser(): void
    {
        $this->highlight(null);

        // Reset everything except mount-time config (reset() falls back to class defaults,
        // which would re-enable URL tracking and drop the tenant base path), the
        // session-persisted display preferences (resetting would clobber the stored values)
        // and the picker config: the next open sets that anyway, and keeping it means the
        // browser doesn't change while it reopens for the same field.
        $this->reset(array_diff(array_keys($this->all()), [
            'basePath', 'trackUrl', 'scope', 'sortBy', 'pageSize', 'layout',
            'statePath', 'multiple', 'mime', 'extensions', 'disableMimeFilter',
        ]));
    }

    /**
     * Open this browser as a picker. Payloads for other browser levels are ignored; a payload
     * without a modal id targets the first level, for code that opens the modal itself.
     * It opens the directory of `$highlight`; the info panel fetches that attachment itself
     * (`attachmentInfo` in plugin.js).
     */
    #[On('open-attachment-modal')]
    public function openModal(?string $statePath = null, int|array|null $selected = null, ?bool $multiple = null, ?string $mime = null, ?bool $disableMimeFilter = null, int|string|null $highlight = null, ?string $modalId = null, ?array $extensions = null): void
    {
        if (($modalId ?? AttachmentModalStack::modalId(0)) !== $this->scope) {
            return;
        }

        $this->statePath = $statePath;
        $this->multiple = $multiple ?? false;
        $this->mime = $mime;
        $this->extensions = $extensions ?? [];
        $this->disableMimeFilter = $disableMimeFilter ?? false;

        $this->selected = Arr::wrap($selected);

        if ($highlight) {
            $this->openDirectoryOf((int) $highlight);
        }
    }
}
