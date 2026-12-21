import Sortable from 'sortablejs';
import type { LayoutEditor } from './editor';

/** The unused talkgroups. Dropping a card there takes it off the layout. */
export const UNUSED = 'unused';

/** What can be dragged: the attribute of the lists, that of the items in them, and what a drop does. */
const KINDS = [
    { list: 'dragColumns', item: 'column', drop: (editor: LayoutEditor, id: string, _: string, before: string | null) => editor.moveColumn(id, before) },
    { list: 'dragGroups', item: 'group', drop: (editor: LayoutEditor, id: string, column: string, before: string | null) => editor.moveGroup(id, column, before) },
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
 * - data-drag-columns with data-column items
 * - data-drag-groups="column id" with data-group items
 * - data-drag-cards="group id" with data-card items
 *
 * Columns and groups are dragged by their data-drag-handle. Lists that appear later are picked up by refresh.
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

    return {
        refresh,
        stop: () => {
            lists.forEach((sortable) => sortable.destroy());
            lists.clear();
        },
    };
}
