/** Where a group that is being dragged will go. Kept apart from the page, so that it can be tested. */

export interface Box {
    left: number;
    top: number;
    right: number;
    bottom: number;
}

export interface DropColumn {
    id: string;
    /** The whole column */
    box: Box;
    /** The list of its groups */
    list: Box;
    /** Its groups, without the one that is being dragged */
    groups: { id: string; box: Box }[];
}

export interface Drop {
    column: string;
    /** The group to go in front of, or null for last */
    before: string | null;
    /** The line that shows where, in the page's coordinates */
    line: { left: number; top: number; width: number };
}

/** Columns in the same row start at the same height */
const SAME_ROW = 4;

/**
 * The column under the pointer, and the place in it: in front of the first group whose middle is below the pointer.
 * Below a column that is shorter than its row still counts as that column. Away from every column, the nearest one.
 */
export function dropTarget(x: number, y: number, columns: DropColumn[]): Drop | null {
    const rowBottom = (column: DropColumn) =>
        Math.max(...columns.filter((other) => Math.abs(other.box.top - column.box.top) < SAME_ROW).map((other) => other.box.bottom));

    const column =
        columns.find((candidate) => x >= candidate.box.left && x <= candidate.box.right && y >= candidate.box.top && y <= rowBottom(candidate)) ??
        nearest(x, y, columns);

    if (!column) {
        return null;
    }

    const before = column.groups.find((group) => y < (group.box.top + group.box.bottom) / 2) ?? null;
    const last = column.groups.at(-1);
    const top = before ? before.box.top - 6 : last ? last.box.bottom + 2 : column.list.top + 2;

    return { column: column.id, before: before?.id ?? null, line: { left: column.list.left, top, width: column.list.right - column.list.left } };
}

function nearest(x: number, y: number, columns: DropColumn[]): DropColumn | undefined {
    const distance = ({ box }: DropColumn) => {
        const dx = Math.max(box.left - x, 0, x - box.right);
        const dy = Math.max(box.top - y, 0, y - box.bottom);

        return dx * dx + dy * dy;
    };

    return [...columns].sort((a, b) => distance(a) - distance(b))[0];
}
