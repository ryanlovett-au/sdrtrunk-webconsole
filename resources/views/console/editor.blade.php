{{-- One element, as Alpine's x-if needs. Lists that can be dragged are described in resources/js/console/dragging.ts. --}}
<section class="console-editor" data-editor aria-label="{{ __('Edit layout') }}">
    <div class="console-editor-bar">
        <label class="console-editor-name">
            <span>{{ __('Layout name') }}</span>
            <input type="text" class="console-field" maxlength="60" x-model="editor.name">
        </label>

        <div class="console-editor-selection" x-show="editor.selected.length > 0" aria-live="polite">
            <strong x-text="editor.selected.length + ' ' + @js(__('selected'))"></strong>
            <label>
                <span class="sr-only">{{ __('Move the selected talkgroups to') }}</span>
                <select class="console-field" @change="if ($event.target.value) editor.place(editor.selected, $event.target.value); $event.target.value = ''">
                    <option value="">{{ __('Move to…') }}</option>
                    <template x-for="group in editor.groups" :key="group.id">
                        <option :value="group.id" x-text="group.name || @js(__('Unnamed group'))"></option>
                    </template>
                </select>
            </label>
            <button type="button" class="console-button" x-show="editor.selectedOnLayout()" @click="editor.remove(editor.selected)">{{ __('Take off the layout') }}</button>
            <button type="button" class="console-button" @click="editor.selected = []">{{ __('Clear') }}</button>
        </div>
        <p class="console-secondary" x-show="editor.selected.length === 0">{{ __('Drag groups by their title bar, and talkgroups between groups. Click talkgroups to move several at once.') }}</p>

        <div class="console-editor-actions">
            <button type="button" class="console-button" x-show="editor.id !== null" @click="deleteLayout(@js(__('Delete this layout?')))" :disabled="saving">{{ __('Delete') }}</button>
            <button type="button" class="console-button" @click="cancelEditing(@js(__('Discard your changes?')))">{{ __('Cancel') }}</button>
            <button type="button" class="console-button" x-show="editor.id !== null" @click="saveLayout(true)" :disabled="saving || ! editor.isValid()">{{ __('Save as new') }}</button>
            <button type="button" class="console-button" data-primary @click="saveLayout()" :disabled="saving || ! editor.isValid()">{{ __('Save') }}</button>
        </div>
    </div>

    <div class="console-editor-body">
        <div class="console-editor-columns" data-drag-columns>
            <template x-for="column in editor.columns" :key="column.id">
                <div class="console-editor-column" :data-column="column.id" :style="`--column-width: ${column.width}`">
                    <div class="console-editor-column-bar" data-drag-handle="column" title="{{ __('Drag to move the column') }}">
                        <span class="console-grip" aria-hidden="true">⠿</span>
                        <span x-text="column.width === 1 ? @js(__('1 card wide')) : column.width + ' ' + @js(__('cards wide'))"></span>
                        <button type="button" class="console-small-button" @click="editor.widen(column, -1)" :disabled="column.width === 1" aria-label="{{ __('Narrower') }}" title="{{ __('Narrower') }}">−</button>
                        <button type="button" class="console-small-button" @click="editor.widen(column, 1)" :disabled="column.width === 6" aria-label="{{ __('Wider') }}" title="{{ __('Wider') }}">+</button>
                        <button type="button" class="console-small-button" x-show="column.groups.length === 0" @click="editor.removeColumn(column.id)" aria-label="{{ __('Remove the empty column') }}" title="{{ __('Remove the empty column') }}">×</button>
                    </div>

                    <div class="console-editor-groups" :data-drag-groups="column.id">
                        <template x-for="group in column.groups" :key="group.id">
                            <section class="console-group" :data-group="group.id" :aria-label="group.name">
                                <div class="console-group-header" data-drag-handle="group">
                                    <button type="button" class="console-grip" data-drag-handle="group" title="{{ __('Drag to move the group') }}" :aria-label="@js(__('Move with the arrow keys:')) + ' ' + group.name" @keydown="if ($event.key.startsWith('Arrow')) { $event.preventDefault(); nudgeGroup(group.id, $event.key) }">⠿</button>
                                    <input type="text" class="console-group-input" maxlength="60" x-model="group.name" placeholder="{{ __('Name this group') }}" aria-label="{{ __('Group name') }}" :aria-invalid="group.name.trim() === ''">
                                    <span class="console-group-count" x-text="group.cards.length" title="{{ __('Talkgroups') }}"></span>
                                    <button type="button" class="console-group-button" @click="if (group.cards.length === 0 || confirm(@js(__('Remove this group? Its talkgroups go back to the list.')))) editor.removeGroup(group.id)" :aria-label="@js(__('Remove group')) + ' ' + group.name" title="{{ __('Remove group') }}">×</button>
                                </div>
                                <div class="console-tiles" :data-drag-cards="group.id">
                                    <template x-for="talkgroup in group.cards" :key="talkgroup.id">
                                        <button type="button" class="console-tile" :data-card="talkgroup.id" :aria-pressed="editor.isSelected(talkgroup.id)" @click="editor.toggle(talkgroup.id)" :title="talkgroup.name">
                                            <span class="console-tile-name" x-text="talkgroup.name"></span>
                                            <span class="console-tile-number console-mono" x-text="talkgroup.available ? talkgroup.numbers : @js(__('not in sdrtrunk'))"></span>
                                        </button>
                                    </template>
                                </div>
                            </section>
                        </template>
                    </div>

                    <button type="button" class="console-button" @click="addGroup(column)">{{ __('Add group') }}</button>
                </div>
            </template>

            <div class="console-editor-new" data-drag-groups="new" @click="addColumn()">
                <button type="button">{{ __('New column') }}<small>{{ __('Drop a group here') }}</small></button>
            </div>
        </div>

        <aside class="console-group console-unused" aria-label="{{ __('Not on the layout') }}">
            <div class="console-group-header">
                <h2 class="console-group-name">{{ __('Not on the layout') }}</h2>
                <span class="console-group-count" x-text="editor.unused().length"></span>
            </div>
            <div class="console-unused-search">
                <input type="search" class="console-field" x-model="editor.search" placeholder="{{ __('Search') }}" aria-label="{{ __('Search the unused talkgroups by name, number or group') }}">
                <button type="button" class="console-button" @click="editor.selectFound()" :disabled="editor.found().length === 0">{{ __('Select all') }}</button>
            </div>
            <p class="console-group-empty" x-show="editor.found().length === 0" x-text="editor.search ? @js(__('Nothing matches.')) : @js(__('Every talkgroup is on the layout. Drag one here to take it off.'))"></p>
            <div class="console-tiles" data-drag-cards="unused">
                <template x-for="talkgroup in editor.found()" :key="talkgroup.id">
                    <button type="button" class="console-tile" :data-card="talkgroup.id" :aria-pressed="editor.isSelected(talkgroup.id)" @click="editor.toggle(talkgroup.id)" :title="talkgroup.name">
                        <span class="console-tile-name" x-text="talkgroup.name"></span>
                        <span class="console-tile-number console-mono" x-text="talkgroup.numbers"></span>
                    </button>
                </template>
            </div>
        </aside>
    </div>
</section>
