<section class="flex h-[calc(100dvh-3rem)] w-full flex-col lg:h-[calc(100dvh-4rem)]">
    <div class="mb-4 flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Talkgroups') }}</flux:heading>
            <flux:subheading>{{ __('sdrtrunk’s aliases. Edit them as in a spreadsheet; nothing changes in sdrtrunk until you save.') }}</flux:subheading>
        </div>

        @if ($this->instances->count() > 1)
            <flux:select wire:model.live="instance" class="max-w-xs" :aria-label="__('sdrtrunk')">
                @foreach ($this->instances as $option)
                    <flux:select.option :value="$option->id">{{ $option->name }}</flux:select.option>
                @endforeach
            </flux:select>
        @endif
    </div>

    <div wire:key="editor-{{ $instance }}" x-data="talkgroupEditor($wire)" class="flex min-h-0 flex-1 flex-col gap-3">
        <template x-if="error">
            <flux:callout variant="danger" icon="x-circle" :heading="__('sdrtrunk could not be read')">
                <flux:callout.text x-text="error"></flux:callout.text>
            </flux:callout>
        </template>

        <template x-if="! loading && ! error && ! writable">
            <flux:callout variant="warning" icon="lock-closed" :heading="__('Read only')">
                <flux:callout.text>{{ __('The sdrtrunk account that this app connects with can’t change aliases. In sdrtrunk, give the account the Operator role and create a token that also has playlist.write, then replace the token under sdrtrunk here.') }}</flux:callout.text>
            </flux:callout>
        </template>

        <div class="flex flex-wrap items-center gap-2">
            <flux:input size="sm" icon="magnifying-glass" class="max-w-64" :placeholder="__('Filter')" x-model="filter" @input="setFilter($event.target.value)" :aria-label="__('Filter talkgroups')" />

            <template x-if="writable">
                <div class="flex flex-wrap items-center gap-2">
                    <flux:button size="sm" icon="plus" @click="addRow()">{{ __('Add row') }}</flux:button>
                    <flux:button size="sm" icon="clipboard-document-list" @click="openImport()">{{ __('Import from RadioReference') }}</flux:button>
                    <flux:button size="sm" icon="trash" @click="toggleDeleted()" x-bind:disabled="selectedRows() === 0"><span x-text="deleteLabel()"></span></flux:button>
                    <flux:button size="sm" icon="arrow-uturn-left" @click="undo()" x-bind:disabled="! sheet.canUndo" :aria-label="__('Undo')" :tooltip="__('Undo')" />
                    <flux:button size="sm" icon="arrow-uturn-right" @click="redo()" x-bind:disabled="! sheet.canRedo" :aria-label="__('Redo')" :tooltip="__('Redo')" />
                </div>
            </template>

            <flux:button size="sm" variant="ghost" icon="arrow-path" @click="load()" x-bind:disabled="loading || saving">{{ __('Reload') }}</flux:button>

            <div class="ms-auto flex items-center gap-3">
                <flux:text size="sm" x-show="message" x-text="message"></flux:text>
                <flux:text size="sm" class="text-red-600! dark:text-red-400!" x-show="problems() > 0" x-text="problems() === 1 ? @js(__('1 cell needs fixing')) : problems() + ' ' + @js(__('cells need fixing'))"></flux:text>
                <template x-if="writable">
                    <flux:button size="sm" variant="primary" @click="save()" x-bind:disabled="saving || pending() === 0 || problems() > 0">
                        <span x-text="saving ? @js(__('Saving…')) : pending() === 0 ? @js(__('Saved')) : (pending() === 1 ? @js(__('Save 1 change')) : @js(__('Save')) + ' ' + pending() + ' ' + @js(__('changes')))"></span>
                    </flux:button>
                </template>
            </div>
        </div>

        <div
            class="talkgroup-sheet"
            x-ref="grid"
            tabindex="0"
            role="grid"
            aria-label="{{ __('Talkgroups') }}"
            :aria-rowcount="sheet.view.length + 1"
            @keydown="gridKey($event)"
            @copy="copy($event)"
            @cut="cut($event)"
            @paste="paste($event)"
            @scroll.passive="scrollTop = $el.scrollTop"
        >
            <div class="talkgroup-sheet-row talkgroup-sheet-head" role="row">
                <div class="talkgroup-sheet-gutter" role="columnheader"></div>
                <template x-for="(column, c) in columns" :key="column">
                    <div class="talkgroup-sheet-cell" role="columnheader" x-text="labels[column]"></div>
                </template>
            </div>

            <div class="talkgroup-sheet-body" :style="spacerStyle()">
                <template x-for="item in shown()" :key="item.row.key">
                    <div class="talkgroup-sheet-row" role="row" :style="rowStyle(item.index)" :data-state="rowState(item.row)" :aria-rowindex="item.index + 2">
                        <div class="talkgroup-sheet-gutter" role="rowheader" :title="rowTitle(item.row)" @mousedown.prevent="selectRows(item.index, $event.shiftKey)">
                            <span x-text="item.row.error ? '!' : item.row.id === null ? '+' : item.index + 1"></span>
                        </div>
                        <template x-for="(column, c) in columns" :key="column">
                            <div
                                class="talkgroup-sheet-cell"
                                role="gridcell"
                                :data-state="cellState(item.row, column)"
                                :data-selected="isSelected(item.index, c)"
                                :data-focus="isFocus(item.index, c)"
                                :title="cellTitle(item.row, column)"
                                @mousedown="pointerDown($event, item.index, c)"
                                @mouseover="pointerOver(item.index, c)"
                                @dblclick="startEditing()"
                            >
                                <template x-if="isEditing(item.index, c)">
                                    <input
                                        x-ref="input"
                                        class="talkgroup-sheet-input"
                                        x-model="editing.value"
                                        :list="choices[column] ? 'talkgroup-choices-' + column : null"
                                        @keydown.stop="editorKey($event)"
                                        @blur="commit()"
                                        autocomplete="off"
                                        spellcheck="false"
                                    >
                                </template>
                                <template x-if="! isEditing(item.index, c)">
                                    <span class="talkgroup-sheet-value">
                                        <span x-show="column === 'color' && item.row.color" class="talkgroup-sheet-swatch" :style="{ backgroundColor: item.row.color }"></span>
                                        <span x-text="item.row[column]"></span>
                                    </span>
                                </template>
                            </div>
                        </template>
                    </div>
                </template>
            </div>

            <p class="talkgroup-sheet-empty" x-show="! loading && sheet.view.length === 0" x-text="filter ? @js(__('No talkgroups match the filter.')) : @js(__('sdrtrunk has no aliases yet.'))"></p>
            <p class="talkgroup-sheet-empty" x-show="loading">{{ __('Reading sdrtrunk’s aliases…') }}</p>
        </div>

        <flux:text size="sm" x-show="writable">
            {{ __('Type to replace a cell, Enter or double-click to edit it, Delete to clear. Copy and paste work with Excel and Google Sheets; pasting past the last row adds rows, and pasting a RadioReference talkgroup table imports it. Ctrl+D fills down, Ctrl+Z undoes, Ctrl+S saves.') }}
        </flux:text>

        <flux:modal name="radioreference-import" class="w-full max-w-4xl" :dismissible="false" :escapable="false">
            <div class="space-y-5">
                <div>
                    <flux:heading size="lg">{{ __('Import from RadioReference') }}</flux:heading>
                    <flux:text class="mt-2">{{ __('On the system’s page at RadioReference.com, select a talkgroup table (or several, with their headings), copy it and paste it here. The talkgroups are added to the sheet, where you can check them before saving.') }}</flux:text>
                </div>

                <flux:textarea rows="4" x-model="importText" :placeholder="__('Paste the talkgroup table here')" :aria-label="__('RadioReference talkgroup table')" class="font-mono text-xs" />

                <div class="grid gap-4 sm:grid-cols-3">
                    <flux:field>
                        <flux:label>{{ __('Alias list') }}</flux:label>
                        <flux:input x-model="importOptions.list" list="talkgroup-lists" />
                    </flux:field>
                    <flux:field>
                        <flux:label>{{ __('Protocol') }}</flux:label>
                        <flux:select x-model="importOptions.protocol">
                            <template x-for="(label, name) in protocols" :key="name">
                                <option :value="name" x-text="label" :selected="name === importOptions.protocol"></option>
                            </template>
                        </flux:select>
                    </flux:field>
                    <flux:field>
                        <flux:label>{{ __('Name from') }}</flux:label>
                        <flux:select x-model="importOptions.name">
                            <option value="description">{{ __('Description') }}</option>
                            <option value="alphaTag">{{ __('Alpha tag') }}</option>
                        </flux:select>
                    </flux:field>
                    <flux:field>
                        <flux:label>{{ __('Group from') }}</flux:label>
                        <flux:select x-model="importOptions.group">
                            <option value="tag">{{ __('Tag') }}</option>
                            <option value="category">{{ __('Category') }}</option>
                            <option value="none">{{ __('No group') }}</option>
                        </flux:select>
                    </flux:field>
                    <flux:field>
                        <flux:label>{{ __('Talkgroups already in the list') }}</flux:label>
                        <flux:select x-model="importOptions.existing">
                            <option value="skip">{{ __('Skip') }}</option>
                            <option value="update">{{ __('Update name and group') }}</option>
                        </flux:select>
                    </flux:field>
                    <flux:field>
                        <flux:label>{{ __('Encrypted talkgroups') }}</flux:label>
                        <flux:select x-model="importOptions.encrypted">
                            <option value="import">{{ __('Import') }}</option>
                            <option value="doNotMonitor">{{ __('Import as Do not monitor') }}</option>
                            <option value="skip">{{ __('Skip') }}</option>
                        </flux:select>
                    </flux:field>
                </div>

                <template x-if="importText.trim() !== '' && importTalkgroups().length === 0">
                    <flux:callout variant="warning" icon="exclamation-triangle" :heading="__('No talkgroups found')" :text="__('Copy the table from RadioReference with its heading row (DEC, HEX, Mode, Alpha Tag…).')" />
                </template>

                <template x-if="importTalkgroups().length > 0">
                    <div class="max-h-72 overflow-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
                        <table class="w-full text-sm">
                            <thead class="sticky top-0 bg-zinc-100 text-left dark:bg-zinc-800">
                                <tr>
                                    <th class="px-3 py-1.5 font-medium">{{ __('Talkgroup') }}</th>
                                    <th class="px-3 py-1.5 font-medium">{{ __('Mode') }}</th>
                                    <th class="px-3 py-1.5 font-medium">{{ __('Name') }}</th>
                                    <th class="px-3 py-1.5 font-medium">{{ __('Group') }}</th>
                                    <th class="px-3 py-1.5 font-medium">{{ __('Result') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <template x-for="row in importPlan()" :key="row.source.line">
                                    <tr class="border-t border-zinc-100 dark:border-zinc-800" :class="row.action === 'add' || row.action === 'update' ? '' : 'text-zinc-400 dark:text-zinc-500'">
                                        <td class="px-3 py-1 tabular-nums" x-text="row.source.talkgroup"></td>
                                        <td class="px-3 py-1" x-text="row.source.modeText"></td>
                                        <td class="px-3 py-1" x-text="row.name"></td>
                                        <td class="px-3 py-1" x-text="row.group"></td>
                                        <td class="px-3 py-1">
                                            <span class="font-medium" x-text="actions[row.action]"></span>
                                            <span x-show="row.note" x-text="'· ' + row.note"></span>
                                            <span x-show="row.doNotMonitor">· {{ __('Do not monitor') }}</span>
                                        </td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </div>
                </template>

                <div class="flex items-center gap-3">
                    <flux:text size="sm" x-text="importSummary()"></flux:text>
                    <flux:spacer />
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button variant="primary" @click="applyImport()" x-bind:disabled="! canImport()">{{ __('Add to the sheet') }}</flux:button>
                </div>
            </div>
        </flux:modal>

        <datalist id="talkgroup-lists">
            <template x-for="list in lists()" :key="list">
                <option :value="list"></option>
            </template>
        </datalist>

        <template x-for="(values, column) in choices" :key="column">
            <datalist :id="'talkgroup-choices-' + column">
                <template x-for="value in values" :key="value">
                    <option :value="value"></option>
                </template>
            </datalist>
        </template>
    </div>
</section>
