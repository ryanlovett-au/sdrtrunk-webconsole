import Sortable from 'sortablejs';
import { type Box, type DropColumn, dropTarget } from './drop';
import type { LayoutEditor } from './editor';

/** The unused talkgroups. Dropping a card there takes it off the layout. */
export const UNUSED = 'unused';

/** What can be dragged: the attribute of the lists, that of the items in them, and what a drop does. */
const KINDS = [
    { list: 'dragColumns', item: 'column', drop: (editor: LayoutEditor, id: string, _: string, before: string | null) => editor.moveColumn(id, before) },
    {
        list: 'dragCards',
        item: 'card',
        drop: (editor: LayoutEditor, id: string, group: string, before: string | null) =>
            group === UNUSED ? editor.remove(editor.dragged(id)) : editor.place(editor.dragged(id), group, before),
    },
] as const;

const attribute = (name: string) => `data-${name.replace(/[A-Z]/g, (letter) => `-${letter.toLowerCase()}`)}`;

/**
 * Lets columns, groups and talkgroups be dragged, by mouse or touch. The page draws the lists with these attributes:
 *
 * - data-drag-columns with data-column items, dragged by their data-drag-handle
 * - data-drag-groups="column id" with data-group items, dragged by their title bar (see dragGroups)
 * - data-drag-cards="group id" with data-card items
 *
 * Lists that appear later are picked up by refresh.
 */
export function enableDragging(root: HTMLElement, editor: () => LayoutEditor | null): { refresh: () => void; stop: () => void } {
    const lists = new Map<HTMLElement, Sortable>();

    const create = (element: HTMLElement, { list, item: itemName, drop }: (typeof KINDS)[number]): Sortable => {
        const items = `[${attribute(itemName)}]`;
        let origin: { parent: Node; next: Node | null };

        return Sortable.create(element, {
            draggable: items,
            handle: itemName === 'card' ? undefined : `[data-drag-handle="${itemName}"]`,
            // The fields and buttons on a handle still have to work
            // Sortable takes a list apart at its commas, so none of these may have one inside
            filter: 'input, button:not([data-card]):not([data-drag-handle])',
            preventOnFilter: false,
            group: itemName,
            sort: element.dataset[list] !== UNUSED,
            animation: 120,
            ghostClass: 'is-ghost',
            fallbackClass: 'is-dragged',
            // The browser's own dragging differs between browsers, and doesn't scroll the lists
            forceFallback: true,
            fallbackTolerance: 4,
            scrollSensitivity: 60,
            scrollSpeed: 14,
            // On a touch screen a short press starts a drag, so that a swipe still scrolls
            delay: 200,
            delayOnTouchOnly: true,
            bubbleScroll: true,
            onStart: ({ item }) => {
                // The copy under the pointer is only a picture, that Alpine has to leave alone
                Object.assign((Sortable as unknown as { ghost: object | null }).ghost ?? {}, { _x_ignore: true });
                origin = { parent: item.parentNode as Node, next: item.nextSibling };
                root.dataset.dragging = itemName;
            },
            onEnd: ({ item, to }) => {
                delete root.dataset.dragging;

                let before = item.nextElementSibling as HTMLElement | null;

                while (before && !before.matches(items)) {
                    before = before.nextElementSibling as HTMLElement | null;
                }

                // Alpine draws the lists. It gets the element back where it was, and moves it when the layout changes.
                origin.parent.insertBefore(item, origin.next);

                const layout = editor();

                if (layout) {
                    drop(layout, item.dataset[itemName] as string, to.dataset[list] ?? '', before?.dataset[itemName] ?? null);
                    // Alpine first draws the lists that a drop adds
                    setTimeout(refresh);
                }
            },
        });
    };

    const refresh = () => {
        for (const [element, sortable] of lists) {
            if (!element.isConnected) {
                sortable.destroy();
                lists.delete(element);
            }
        }

        for (const kind of KINDS) {
            for (const element of root.querySelectorAll<HTMLElement>(`[${attribute(kind.list)}]`)) {
                if (!lists.has(element)) {
                    lists.set(element, create(element, kind));
                }
            }
        }
    };

    refresh();
    const stopGroups = dragGroups(root, editor, () => setTimeout(refresh));

    return {
        refresh,
        stop: () => {
            lists.forEach((sortable) => sortable.destroy());
            lists.clear();
            stopGroups();
        },
    };
}

/** How far the pointer moves before a press on a title bar becomes a drag, so that the name can still be clicked */
const DRAG_DISTANCE = 5;

/**
 * Groups are dragged by their title bar. Nothing on the page moves until the group is let go: a line shows where it
 * will go, so that the place under the pointer stays where it was. Escape puts it back.
 */
function dragGroups(root: HTMLElement, editor: () => LayoutEditor | null, dropped: () => void): () => void {
    const box = (element: Element): Box => {
        const { left, top, right, bottom } = element.getBoundingClientRect();

        return { left, top, right, bottom };
    };

    const columns = (dragged: string): DropColumn[] =>
        [...root.querySelectorAll<HTMLElement>('[data-column]')].map((column) => {
            const list = column.querySelector('[data-drag-groups]') as HTMLElement;

            return {
                id: list.dataset.dragGroups as string,
                box: box(column),
                list: box(list),
                groups: [...list.querySelectorAll<HTMLElement>(':scope > [data-group]')]
                    .filter((group) => group.dataset.group !== dragged)
                    .map((group) => ({ id: group.dataset.group as string, box: box(group) })),
            };
        });

    const press = (event: PointerEvent) => {
        const target = event.target as HTMLElement;
        const header = target.closest<HTMLElement>('[data-group] > .console-group-header');

        // The title bar's other buttons do what they say
        if (event.button !== 0 || !header || target.closest('button:not([data-drag-handle])')) {
            return;
        }

        const group = header.parentElement as HTMLElement;
        const id = group.dataset.group as string;
        const name = header.querySelector('input')?.value ?? '';
        const [startX, startY] = [event.clientX, event.clientY];
        let drag: { ghost: HTMLElement; line: HTMLElement; drop: ReturnType<typeof dropTarget> } | null = null;

        const begin = () => {
            (document.activeElement as HTMLElement | null)?.blur();
            getSelection()?.removeAllRanges();
            root.dataset.dragging = 'group';
            group.classList.add('is-ghost');

            const ghost = document.createElement('div');
            ghost.className = 'console-drag-ghost';
            ghost.textContent = name;
            ghost.style.width = `${Math.min(header.offsetWidth, 320)}px`;

            const line = document.createElement('div');
            line.className = 'console-drop-line';
            root.append(ghost, line);

            return { ghost, line, drop: null };
        };

        const move = (moved: PointerEvent) => {
            if (!drag && Math.hypot(moved.clientX - startX, moved.clientY - startY) < DRAG_DISTANCE) {
                return;
            }

            drag ??= begin();
            moved.preventDefault();
            scrollNear(moved.clientY);
            drag.ghost.style.transform = `translate(${moved.clientX + 12}px, ${moved.clientY + 8}px)`;
            drag.drop = dropTarget(moved.clientX, moved.clientY, columns(id));

            if (drag.drop) {
                Object.assign(drag.line.style, { left: `${drag.drop.line.left}px`, top: `${drag.drop.line.top}px`, width: `${drag.drop.line.width}px` });
            }
        };

        const end = (put: boolean) => {
            removeEventListener('pointermove', move);
            removeEventListener('pointerup', release);
            removeEventListener('pointercancel', cancel);
            removeEventListener('keydown', escape);

            if (!drag) {
                return;
            }

            drag.ghost.remove();
            drag.line.remove();
            group.classList.remove('is-ghost');
            delete root.dataset.dragging;

            const layout = editor();

            if (put && drag.drop && layout) {
                layout.moveGroup(id, drag.drop.column, drag.drop.before);
                dropped();
            }
        };

        const release = () => end(true);
        const cancel = () => end(false);
        const escape = (key: KeyboardEvent) => key.key === 'Escape' && end(false);

        addEventListener('pointermove', move);
        addEventListener('pointerup', release);
        addEventListener('pointercancel', cancel);
        addEventListener('keydown', escape);
    };

    /** Near the top or bottom of the columns, they scroll */
    const scrollNear = (y: number) => {
        const scroller = root.querySelector('[data-drag-columns]') as HTMLElement;
        const { top, bottom } = scroller.getBoundingClientRect();

        if (y < top + 60) {
            scroller.scrollTop -= 14;
        } else if (y > bottom - 60) {
            scroller.scrollTop += 14;
        }
    };

    root.addEventListener('pointerdown', press);

    return () => root.removeEventListener('pointerdown', press);
}
