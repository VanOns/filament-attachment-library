const OVERLAY_BOTTOM_GAP = 24
const OVERLAY_MIN_HEIGHT = 160

const findAttachmentModal = (level) => document.querySelector(`[data-attachment-modal-level="${level}"]`)

/**
 * Whether an open-attachment-modal payload is meant for the browser of the given scope. A payload
 * without a modal id targets the first level, like in AttachmentBrowser::openModal().
 */
const opensScope = (payload, scope) => (payload.modalId ?? 'attachment-modal') === scope

// Like Path::sanitize() for the paths compared here: no leading, trailing or double slashes.
const normalizePath = (path) => (path ?? '').split('/').filter(Boolean).join('/')

// Browser methods and properties that replace the listing, see attachmentListing. Searching is left
// out on purpose: a skeleton on every keystroke would flicker.
const LISTING_METHODS = ['openPath', 'gotoPage', 'previousPage', 'nextPage', 'setPage']
const LISTING_PROPERTIES = ['sortBy', 'mime', 'pageSize']

/**
 * Resolve the browser modal of the given stack level, asking the modal stack to render it first
 * when it does not exist yet.
 */
const attachmentModal = (level) => {
    const existing = findAttachmentModal(level)
    if (existing) return Promise.resolve(existing)

    return new Promise((resolve) => {
        const observer = new MutationObserver(() => {
            const modal = findAttachmentModal(level)
            if (!modal) return

            observer.disconnect()
            // Let Alpine initialise the new modal before it receives the open events.
            Alpine.nextTick(() => resolve(modal))
        })

        observer.observe(document.body, { childList: true, subtree: true })
        Livewire.dispatch('grow-attachment-modal-stack', { level })
    })
}

/**
 * Shared drop-to-upload pipeline, used by the attachment browser (uploads to its own
 * Livewire component) and the attachment field (uploads to its nested uploader component).
 *
 * Config:
 * - maxBytes: ?int        Livewire temp-upload limit; oversized files are rejected client-side
 * - mime: ?string         mime pattern ('image/*' or exact); null accepts everything
 * - extensions: string[]  lowercase extensions; empty accepts everything
 * - disabled: bool        static disabled flag (field)
 * - wireDisabled: bool    read `disabled` from the Livewire component instead (browser)
 * - nestedUploader: bool  upload to the nested attachment-field-uploader instead of $wire
 * - measureOverlay: bool  size the sticky overlay box to the visible window (browser)
 * - messages: { tooLarge, wrongType, failed }
 */
const dropZone = (config) => ({
    dragDepth: 0,
    uploading: false,
    progress: 0,

    isFileDrag(event) {
        return Array.from(event.dataTransfer?.types ?? []).includes('Files')
    },

    dropDisabled() {
        if (config.wireDisabled ? this.$wire.disabled : (config.disabled ?? false)) return true

        // Block drops while a modal above this zone is open (e.g. the create-directory modal
        // above the library, or a nested browser level) — Filament marks open modals with the
        // fi-modal-open class, and later modals in the document render on top.
        return Array.from(document.querySelectorAll('.fi-modal-open')).some(
            (modal) =>
                !modal.contains(this.$root) &&
                this.$root.compareDocumentPosition(modal) & Node.DOCUMENT_POSITION_FOLLOWING,
        )
    },

    // The extension is checked on the name: browsers often report no type for e.g. .srt files.
    matchesFilter(file) {
        const extensions = config.extensions ?? []
        if (extensions.length && !extensions.includes(file.name.split('.').pop().toLowerCase())) return false

        if (!config.mime) return true
        if (config.mime.endsWith('/*')) return file.type.startsWith(config.mime.slice(0, -1))

        return file.type === config.mime
    },

    uploadTarget() {
        if (!config.nestedUploader) return this.$wire

        const marker = this.$root.querySelector('[data-attachment-uploader]')

        return marker ? Livewire.find(marker.getAttribute('wire:id')) : null
    },

    notifyFile(title, body) {
        new FilamentNotification().title(title).body(body).danger().send()
    },

    onDragEnter(event) {
        if (!this.isFileDrag(event) || this.dropDisabled()) return

        this.dragDepth++
        this.$nextTick(() => this.updateOverlayHeight())
    },

    onDragLeave() {
        if (this.dragDepth > 0) this.dragDepth--
    },

    handleDrop(event) {
        this.dragDepth = 0

        // Directories arrive as 0-byte entries without a mime type; skip them.
        const files = Array.from(event.dataTransfer.files ?? []).filter((file) => file.size > 0 || file.type !== '')

        this.uploadFiles(files)
    },

    openFileDialog() {
        this.$refs.fileInput?.click()
    },

    onFilesChosen(event) {
        this.uploadFiles(Array.from(event.target.files ?? []))

        // Clear so picking the same file again still fires a change event.
        event.target.value = ''
    },

    // Shared pipeline for dropped and explorer-picked files: constraint
    // filtering, then upload into the component's droppedFiles property.
    uploadFiles(files) {
        if (this.dropDisabled() || this.uploading) return

        files
            .filter((file) => !this.matchesFilter(file))
            .forEach((file) => {
                this.notifyFile(file.name, config.messages.wrongType)
            })
        files = files.filter((file) => this.matchesFilter(file))

        // Pre-check Livewire's temp-upload size limit so oversized files fail per-file, by name.
        if (config.maxBytes) {
            files
                .filter((file) => file.size > config.maxBytes)
                .forEach((file) => {
                    this.notifyFile(file.name, config.messages.tooLarge)
                })
            files = files.filter((file) => file.size <= config.maxBytes)
        }

        // Components may impose a file count limit (e.g. the field's maxItems).
        files = this.limitFiles ? this.limitFiles(files) : files

        if (!files.length) return

        const target = this.uploadTarget()
        if (!target) return

        this.uploading = true
        this.progress = 0
        this.$nextTick(() => this.updateOverlayHeight())

        let filesFinished = 0
        const total = files.length

        const fileFinished = (index) => {
            filesFinished++

            if (filesFinished >= total) {
                this.uploading = false
                this.progress = 0
            } else {
                uploadFile(index + 1)
            }
        }

        const uploadFile = (index) => {
            if (index >= total) {
                return
            }

            const file = files[index]

            target.upload(
                'droppedFiles',
                file,
                () => {
                    fileFinished(index)
                },
                () => {
                    this.notifyFile(file.name, config.messages.failed)
                    fileFinished(index)
                },
                (event) => {
                    this.progress = Math.round(((filesFinished + event.detail.progress / 100) / total) * 100)
                },
            )
        }

        uploadFile(0)
    },

    // The sticky box is sized to the visible window: from its current top down to the viewport bottom.
    updateOverlayHeight() {
        if (!config.measureOverlay) return

        const box = this.$refs.dropBox
        if (!box || (this.dragDepth === 0 && !this.uploading)) return

        box.style.height =
            Math.max(OVERLAY_MIN_HEIGHT, window.innerHeight - box.getBoundingClientRect().top - OVERLAY_BOTTOM_GAP) +
            'px'
    },
})

document.addEventListener('alpine:init', () => {
    Alpine.data('attachmentDropZone', dropZone)

    /**
     * AttachmentField: the drop zone plus the field's own state handling.
     *
     * Extra config: state (entangled), statePath, multiple, selectedEvent, uploadedEvent.
     */
    Alpine.data('attachmentField', (config) => ({
        ...dropZone(config),

        state: config.state,

        init() {
            this.onSelected = (event) => {
                this.state = event.detail.selected
            }
            this.onUploaded = (event) => {
                this.mergeUploaded(event.detail.ids)
            }

            window.addEventListener(config.selectedEvent, this.onSelected)
            window.addEventListener(config.uploadedEvent, this.onUploaded)
        },

        destroy() {
            window.removeEventListener(config.selectedEvent, this.onSelected)
            window.removeEventListener(config.uploadedEvent, this.onUploaded)
        },

        // Opens the next stack level, so picking from inside a browser modal (e.g. its edit
        // action) keeps the state of the browser below. The highlighted attachment's path lets
        // the browser tell right away whether it is going to open another directory.
        async openBrowser(highlight = null, highlightPath = null) {
            const level = Math.min(
                document.querySelectorAll('[data-attachment-modal-level].fi-modal-open').length,
                window.filamentData.fal.maxModalLevels - 1,
            )
            const id = (await attachmentModal(level)).dataset.fiModalId

            this.$dispatch('open-attachment-modal', {
                mime: config.mime,
                selected: this.state,
                multiple: config.multiple,
                statePath: config.statePath,
                extensions: config.extensions,
                disableMimeFilter: config.mime !== null || config.extensions.length > 0,
                highlight: highlight,
                highlightPath: highlightPath,
                modalId: id,
            })
            this.$dispatch('open-modal', { id })
        },

        onAttachmentRemoved(event) {
            this.state = config.multiple ? this.state.filter((id) => id !== event.detail.id) : null
        },

        onAttachmentReordered(event) {
            this.state = event.detail.ids
        },

        stateIds() {
            return Array.isArray(this.state) ? this.state : this.state ? [this.state] : []
        },

        // Cap a drop to the remaining slots: 1 for single fields, maxItems minus current selection otherwise.
        limitFiles(files) {
            const remaining = config.multiple
                ? config.maxItems
                    ? Math.max(0, config.maxItems - this.stateIds().length)
                    : files.length
                : 1

            if (files.length > remaining) {
                this.notifyFile(
                    config.messages.tooMany,
                    files
                        .slice(remaining)
                        .map((file) => file.name)
                        .join(', '),
                )
            }

            return files.slice(0, remaining)
        },

        mergeUploaded(ids) {
            if (!config.multiple) {
                this.state = ids[ids.length - 1]

                return
            }

            const merged = [...new Set([...this.stateIds(), ...ids])]

            this.state = config.maxItems ? merged.slice(0, config.maxItems) : merged
        },
    }))

    /**
     * Selection state for the attachment browser grid/list. Owns the `selected` array (entangled with
     * the Livewire component) so the selection ring updates instantly on click, with no round-trip.
     * The server stays authoritative: every click also fires $wire.highlight() to refresh the info
     * sidebar, and that commit carries the entangled array back to the server for persistence/save.
     *
     * `multiple`/`disabled` are read live from $wire on every click rather than snapshotted: a single
     * browser/modal instance is shared by every field on the page, so these flip between opens and a
     * captured value would go stale (e.g. a multiple field stuck in single-select).
     */
    Alpine.data('attachmentSelection', (config) => ({
        selected: config.state,

        // A non-sequential PHP array (e.g. keys left behind by a filter without reindexing)
        // round-trips through Livewire as a JS object instead of an array; guard against that
        // shape here too, on top of keeping the PHP side reindexed.
        selectedIds() {
            return Array.isArray(this.selected) ? this.selected : Object.values(this.selected ?? {})
        },

        // Loose comparison on purpose: ids can arrive as numbers (json_encode) or strings (attribute
        // bag / DB keys), and the entangled array mixes both. == keeps the ring in sync regardless.
        isSelected(id) {
            return this.selectedIds().some((item) => item == id)
        },

        toggle(id) {
            if (this.$wire.get('disabled')) return

            if (this.isSelected(id)) {
                this.selected = this.selectedIds().filter((item) => item != id)
                this.$wire.highlight(null)

                return
            }

            this.selected = this.$wire.get('multiple') ? [...this.selectedIds(), id] : [id]
            // Show the info panel's loading state instantly; the Livewire fetch clears it on arrival.
            this.$dispatch('attachment-info-loading', { scope: this.$wire.scope })
            this.$wire.highlight(id)
        },
    }))

    /**
     * Info panel of a browser. Shows a skeleton while an attachment loads, and fetches the attachment
     * an open payload highlights itself, in parallel with the browser's own update.
     *
     * When the browser clears the highlight (e.g. on opening a folder), the empty state shows in the
     * same frame as the browser's update. While Livewire handles that response, Alpine only applies
     * `cleared` a frame later, so it is mirrored onto the element's class right away (see plugin.css).
     */
    Alpine.data('attachmentInfo', () => ({
        loading: false,
        cleared: false,

        init() {
            const scope = this.$wire.scope

            // On the lazy first load, the modal wrapper only replays the open payload after this panel has rendered.
            this.loading = !!this.$data.pendingOpen?.highlight

            this.highlightEvent = `highlight-attachment.${scope}`
            this.onHighlight = (event) => {
                // Custom code may dispatch the id as a positional parameter.
                if ((event.detail?.id ?? event.detail?.[0]) != null) return

                this.loading = false
                this.setCleared(true)
            }
            this.onLoading = (event) => {
                if (event.detail.scope !== scope) return

                this.setCleared(false)
                this.loading = true
            }
            this.onReady = (event) => {
                if (event.detail.scope !== scope) return

                this.loading = false
                this.setCleared(false)
            }
            this.onOpen = (event) => {
                if (!event.detail.highlight || !opensScope(event.detail, scope)) return

                this.setCleared(false)
                this.loading = true
                this.$wire.highlightAttachment(event.detail.highlight)
            }

            window.addEventListener(this.highlightEvent, this.onHighlight)
            window.addEventListener('attachment-info-loading', this.onLoading)
            window.addEventListener('attachment-info-ready', this.onReady)
            window.addEventListener('open-attachment-modal', this.onOpen)
        },

        destroy() {
            window.removeEventListener(this.highlightEvent, this.onHighlight)
            window.removeEventListener('attachment-info-loading', this.onLoading)
            window.removeEventListener('attachment-info-ready', this.onReady)
            window.removeEventListener('open-attachment-modal', this.onOpen)
        },

        setCleared(cleared) {
            this.cleared = cleared
            this.$el.classList.toggle('fal-info-cleared', cleared)
        },
    }))

    /**
     * Breadcrumbs, directories and files of a browser. A request that replaces them (opening another
     * directory or page, sorting, filtering) shows a skeleton until its response has rendered, which
     * then fades into the new listing. A picker that opens on an attachment in another directory does
     * the same, so the directory the browser was in doesn't show first.
     */
    Alpine.data('attachmentListing', () => ({
        switching: false,

        init() {
            // On the lazy first load, the modal wrapper only replays the open payload after this listing has rendered.
            this.switching = this.opensOtherDirectory(this.$data.pendingOpen)

            this.unhookCommit = Livewire.hook('commit', ({ component, commit, succeed, fail }) => {
                if (component.id !== this.$wire.$id || !this.replacesListing(commit)) return

                this.holdHeight()
                this.switching = true

                const done = () => {
                    this.switching = false
                    this.$nextTick(() => this.easeToNaturalHeight())
                }
                succeed(done)
                fail(done)
            })
        },

        destroy() {
            this.unhookCommit?.()
        },

        replacesListing({ calls = [], updates = {} }) {
            const replacingCall = ({ method, params }) =>
                LISTING_METHODS.includes(method) ||
                (method === '__dispatch' && params[0] === 'open-path') ||
                (method === '__dispatch' &&
                    params[0] === 'open-attachment-modal' &&
                    opensScope(params[1], this.$wire.scope) &&
                    this.opensOtherDirectory(params[1]))

            return calls.some(replacingCall) || Object.keys(updates).some((key) => LISTING_PROPERTIES.includes(key))
        },

        // Keeps the browser at its height while the skeleton shows, so the skeleton or a cleared info
        // panel doesn't make it jump. A browser that isn't shown yet (a modal that opens) keeps its own.
        holdHeight() {
            const content = this.$refs.content
            clearTimeout(this.releaseTimer)
            if (!content.offsetParent) return

            content.style.transition = ''
            content.style.height = `${content.offsetHeight}px`
            content.style.overflow = 'hidden'
        },

        // Eases the browser to the height of the new listing along with the fade, instead of jumping
        // to it once the skeleton is gone.
        easeToNaturalHeight() {
            const { content, skeleton } = this.$refs
            if (!content.offsetParent) return this.releaseHeight()

            const from = content.offsetHeight
            const to = this.naturalHeight()

            content.style.overflow = 'hidden'
            content.style.height = `${from}px`
            content.getBoundingClientRect()
            content.style.transition = 'height 300ms ease-out'
            content.style.height = `${to}px`

            // Until the skeleton has faded out, it still shares the listing's grid cell.
            const release = () => {
                if (this.switching) return
                if (skeleton.style.display !== 'none') return requestAnimationFrame(release)

                this.releaseHeight()
            }
            this.releaseTimer = setTimeout(release, 300)
        },

        releaseHeight() {
            const content = this.$refs.content
            content.style.height = ''
            content.style.overflow = ''
            content.style.transition = ''
        },

        // The height with the new listing and without the fading skeleton, which share a grid cell.
        // Alpine may not have shown the listing yet, so both are set for the measurement.
        naturalHeight() {
            const { content, skeleton, list } = this.$refs
            const styles = [content.style.height, skeleton.style.display, list.style.display]

            content.style.height = ''
            skeleton.style.display = 'none'
            list.style.display = ''
            const natural = content.offsetHeight
            ;[content.style.height, skeleton.style.display, list.style.display] = styles

            return natural
        },

        opensOtherDirectory(payload) {
            if (!payload?.highlight || payload.highlightPath === undefined) return false

            return (
                normalizePath(payload.highlightPath) !==
                normalizePath(`${this.$wire.basePath ?? ''}/${this.$wire.currentPath ?? ''}`)
            )
        },
    }))

    /**
     * Mime-type filter in the browser toolbar. Shown or hidden the moment a picker opens, rather than
     * after the browser has re-rendered, so the toolbar doesn't shift. Config: hidden.
     */
    Alpine.data('attachmentMimeFilter', (config) => ({
        hidden: config.hidden,

        init() {
            // On the lazy first load, the browser renders before the modal wrapper replays the open payload.
            if (this.$data.pendingOpen?.disableMimeFilter) this.hidden = true

            this.onOpen = (event) => {
                if (opensScope(event.detail, this.$wire.scope)) this.hidden = !!event.detail.disableMimeFilter
            }

            window.addEventListener('open-attachment-modal', this.onOpen)
        },

        destroy() {
            window.removeEventListener('open-attachment-modal', this.onOpen)
        },
    }))

    /**
     * Drag-to-reorder for the selected items in an AttachmentField. Config: group.
     */
    Alpine.data('attachmentSortable', (config) => ({
        init() {
            if (!window.Sortable) return

            // Stop the SortableJS 'end' event from bubbling to Filament components that also sort (e.g. repeaters).
            this.$el.addEventListener('end', (event) => event.stopPropagation(), true)

            new window.Sortable(this.$el, {
                animation: 150,
                draggable: '[data-attachment-id]',
                handle: '[data-drag-handle]',
                ghostClass: 'opacity-50',
                group: config.group,
                onEnd: () => {
                    const ids = Array.from(this.$el.querySelectorAll('[data-attachment-id]')).map((el) =>
                        Number(el.dataset.attachmentId),
                    )
                    this.$dispatch('attachment-reordered', { ids })
                },
            })
        },
    }))

    /**
     * The attachment browser inside the modal is lazy-loaded, so it misses events dispatched
     * before its first load (e.g. the open-attachment-modal payload carrying the statePath when
     * the modal is first opened). Buffer the latest payload and replay it once the component
     * announces itself via attachment-browser-loaded. Config: scope (the modal id).
     *
     * On close, the browser is only reset once the modal is hidden, so the reset doesn't show while
     * the modal fades out.
     */
    Alpine.data('attachmentModalBuffer', (config) => ({
        pendingOpen: null,

        init() {
            this.onOpen = (event) => {
                if (!opensScope(event.detail, config.scope)) return

                // Reopened before it was hidden: keep the browser as it is rather than reset it while it opens.
                this.hiddenObserver?.disconnect()
                this.pendingOpen = event.detail
            }
            this.onLoaded = (event) => {
                if (event.detail.scope !== config.scope || !this.pendingOpen) return

                this.$dispatch('open-attachment-modal', this.pendingOpen)
                this.pendingOpen = null
            }
            this.onClose = (event) => {
                if (event.detail.id === config.scope) this.resetWhenHidden()
            }

            window.addEventListener('open-attachment-modal', this.onOpen)
            window.addEventListener('attachment-browser-loaded', this.onLoaded)
            window.addEventListener('close-modal', this.onClose)
        },

        destroy() {
            window.removeEventListener('open-attachment-modal', this.onOpen)
            window.removeEventListener('attachment-browser-loaded', this.onLoaded)
            window.removeEventListener('close-modal', this.onClose)
            this.hiddenObserver?.disconnect()
        },

        resetWhenHidden() {
            const modal = this.$el.closest('[data-attachment-modal-level]')
            const reset = () => this.$dispatch(`attachment-modal-hidden.${config.scope}`)

            this.hiddenObserver?.disconnect()

            if (modal.style.display === 'none') return reset()

            // Alpine hides the modal with display: none once its leave transition has finished.
            this.hiddenObserver = new MutationObserver(() => {
                if (modal.style.display !== 'none') return

                this.hiddenObserver.disconnect()
                reset()
            })
            this.hiddenObserver.observe(modal, { attributes: true, attributeFilter: ['style'] })
        },
    }))

    /**
     * Focal point picker. Config: state (entangled { x, y } in percentages).
     */
    Alpine.data('attachmentFocalPicker', (config) => ({
        state: config.state,

        setPosition(event) {
            this.state = {
                x: Math.round((event.offsetX / event.target.width) * 100),
                y: Math.round((event.offsetY / event.target.height) * 100),
            }
        },

        reset() {
            this.state = { x: 50, y: 50 }
        },

        // Used by the crop previews, so they follow the marker.
        objectPosition() {
            return `${this.state?.x ?? 50}% ${this.state?.y ?? 50}%`
        },
    }))
})
