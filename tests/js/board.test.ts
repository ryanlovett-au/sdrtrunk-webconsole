import { afterEach, beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { Board, type Card } from '../../resources/js/console/board';
import type { Call, Talkgroup } from '../../resources/js/console/types';

const own = { id: null, name: null, columns: null, settings: null, saved: [] };

const talkgroup = (id: string): Talkgroup => ({ id, name: `${id} dispatch`, numbers: '101', color: null, available: true });

const call = (id: number, talkgroups: string[], extra: Partial<Call> = {}): Call => ({
    id,
    instance_id: 'home',
    talkgroup_ids: talkgroups,
    active: true,
    started_at: 0,
    duration_ms: 0,
    encrypted: false,
    clear_alert: false,
    to: { value: 101, label: '00101', alias: null },
    patched: [],
    from: { value: 5, label: `radio ${id}`, alias: null },
    protocol: 'APCO25',
    system: null,
    site: 'Site 1',
    frequency: null,
    ...extra,
});

describe('Board', () => {
    let board: Board;
    const card = (id: string): Card => board.groups.flatMap((group) => group.cards).find((c) => c.talkgroup.id === id)!;

    beforeEach(() => {
        vi.useFakeTimers();
        board = new Board();
        board.setLayout({
            ...own,
            groups: [
                { id: 'a', name: 'Emergency', cards: [{ talkgroup: talkgroup('fire') }, { talkgroup: talkgroup('ems') }] },
                { id: 'b', name: 'Other', cards: [{ talkgroup: talkgroup('works') }] },
            ],
        });
    });

    afterEach(() => vi.useRealTimers());

    it('lights up a card during a call, then lets it hang before it goes idle', () => {
        board.updateCall(call(1, ['fire']));
        expect(card('fire')).toMatchObject({ state: 'active', talker: 'radio 1', site: 'Site 1' });
        expect(card('ems').state).toBe('idle');
        expect(board.activeCount(board.groups[0])).toBe(1);

        board.updateCall(call(1, ['fire'], { active: false }));
        expect(card('fire')).toMatchObject({ state: 'hang', talker: 'radio 1' });

        vi.advanceTimersByTime(2000);
        expect(card('fire')).toMatchObject({ state: 'idle', talker: '', recent: ['radio 1'] });
    });

    it('sums up a collapsed group, oldest call first, at most four rows', () => {
        const names = ['g1', 'g2', 'g3', 'g4', 'g5', 'g6'];
        board.setLayout({ ...own, groups: [{ id: 'a', name: 'Many', cards: names.map((name) => ({ talkgroup: talkgroup(name) })) }] });
        const group = board.groups[0];
        const rows = () => board.summary(group).rows.map((row) => row.talkgroup.id);

        expect(board.summary(group)).toEqual({ rows: [], more: 0 });

        board.updateCall(call(1, ['g3']));
        vi.advanceTimersByTime(10);
        board.updateCall(call(2, ['g1'], { encrypted: true }));
        expect(rows()).toEqual(['g3', 'g1']);

        // A call that ends stays in its place while it hangs, and a new call there doesn't move it
        board.updateCall(call(1, ['g3'], { active: false }));
        board.updateCall(call(3, ['g3']));
        expect(rows()).toEqual(['g3', 'g1']);

        for (const [index, name] of ['g2', 'g4', 'g5', 'g6'].entries()) {
            vi.advanceTimersByTime(10);
            board.updateCall(call(10 + index, [name]));
        }

        expect(board.summary(group)).toMatchObject({ rows: [{ state: 'active' }, { state: 'encrypted' }, {}, {}], more: 2 });
        expect(rows()).toEqual(['g3', 'g1', 'g2', 'g4']);
    });

    it('a new call ends the hang', () => {
        board.updateCall(call(1, ['fire']));
        board.updateCall(call(1, ['fire'], { active: false }));
        vi.advanceTimersByTime(1000);
        board.updateCall(call(2, ['fire'], { encrypted: true }));
        vi.advanceTimersByTime(5000);

        expect(card('fire').state).toBe('encrypted');

        board.updateCall(call(2, ['fire'], { active: false, encrypted: true }));
        expect(card('fire').state).toBe('hang-encrypted');
    });

    it('shows a clear audio alert until the hang after the call', () => {
        board.updateCall(call(1, ['fire'], { clear_alert: true }));
        expect(card('fire').state).toBe('clear');

        board.updateCall(call(1, ['fire'], { active: false, clear_alert: true }));
        expect(card('fire').state).toBe('hang-clear');

        vi.advanceTimersByTime(5000);
        expect(card('fire').state).toBe('idle');
    });

    it('stays lit while another call to the same talkgroup continues', () => {
        board.updateCall(call(1, ['fire']));
        board.updateCall(call(2, ['fire']));
        board.updateCall(call(2, ['fire'], { active: false }));

        expect(card('fire')).toMatchObject({ state: 'active', talker: 'radio 1' });
    });

    it('lights up every card of a patch', () => {
        board.updateCall(call(1, ['fire', 'works']));

        expect([card('fire').state, card('works').state, card('ems').state]).toEqual(['active', 'active', 'idle']);
    });

    it('moves a call that changes talkgroup', () => {
        board.updateCall(call(1, ['fire']));
        board.updateCall(call(1, ['ems']));

        expect([card('fire').state, card('ems').state]).toEqual(['hang', 'active']);
        expect(board.log).toHaveLength(1);
    });

    it('takes back a removed call', () => {
        board.updateCall(call(1, ['fire']));
        board.removeCall(1);

        expect(board.log).toHaveLength(0);
        vi.advanceTimersByTime(2000);
        expect(card('fire').state).toBe('idle');
    });

    it('starts from the calls the relay has, without hanging cards', () => {
        board.updateCall(call(1, ['fire']));
        board.setCalls([call(2, ['works'], { active: false }), call(3, ['ems'])]);

        expect([card('fire').state, card('ems').state, card('works').state]).toEqual(['idle', 'active', 'idle']);
        expect(board.log.map(({ id }) => id)).toEqual([3, 2]);
        expect(card('works').recent).toEqual(['radio 2']);
    });

    it('keeps what cards show when the layout changes', () => {
        board.updateCall(call(1, ['fire']));
        board.setLayout({ ...own, groups: [{ id: 'a', name: 'Renamed', cards: [{ talkgroup: { ...talkgroup('fire'), name: 'New name' } }] }] });

        expect(card('fire')).toMatchObject({ state: 'active', talkgroup: { name: 'New name' } });
        expect(board.label(call(1, ['fire']))).toBe('Renamed – New name');

        board.updateCall(call(1, ['fire'], { active: false }));
        expect(card('fire').state).toBe('hang');
    });

    it('names calls that are not on a card by their alias or number', () => {
        expect(board.label(call(1, [], { to: { value: 9, label: '00009', alias: 'Airport' } }))).toBe('Airport');
        expect(board.label(call(1, []))).toBe('00101');
        expect(board.isOnBoard(call(1, []))).toBe(false);
    });

    it('keeps a limited log and the last talkers without repeats', () => {
        for (let id = 1; id <= 250; id++) {
            board.updateCall(call(id, ['fire'], { active: false, from: { value: 1, label: `radio ${id % 5}`, alias: null } }));
        }

        expect(board.log).toHaveLength(200);
        expect(card('fire').recent).toEqual(['radio 0', 'radio 4', 'radio 3']);
    });
});
