import { describe, expect, it } from 'vitest';
import { matchesTicket, ticketFromQuery } from './ticketFilter';

describe('matchesTicket', () => {
    it('matches everything while empty', () => {
        expect(matchesTicket('PB-31', '')).toBe(true);
        expect(matchesTicket('PB-31', '  ,  ')).toBe(true);
    });

    it('matches a number from the start of the ticket number', () => {
        expect(matchesTicket('PB-31', '31')).toBe(true);
        expect(matchesTicket('PB-31', '3')).toBe(true);
        expect(matchesTicket('PB-310', '31')).toBe(true);
        expect(matchesTicket('PB-131', '31')).toBe(false);
        expect(matchesTicket('PB-3', '31')).toBe(false);
    });

    it('matches a key with a number however it is written', () => {
        expect(matchesTicket('PB-31', 'PB-31')).toBe(true);
        expect(matchesTicket('PB-31', 'pb31')).toBe(true);
        expect(matchesTicket('PB-31', 'pb-3')).toBe(true);
        expect(matchesTicket('PB-31', 'pb')).toBe(true);
        expect(matchesTicket('PB-31', 'cast-31')).toBe(false);
    });

    it('matches any of several tickets', () => {
        expect(matchesTicket('PB-34', '31, 34')).toBe(true);
        expect(matchesTicket('PB-34', '31 34')).toBe(true);
        expect(matchesTicket('PB-35', '31 34')).toBe(false);
    });

    it('reads the number after the last dash of a key that has digits', () => {
        expect(matchesTicket('A1-7', '7')).toBe(true);
        expect(matchesTicket('A1-7', '1')).toBe(false);
    });
});

describe('ticketFromQuery', () => {
    it('names a ticket written with its key', () => {
        expect(ticketFromQuery('PB-31', null)).toBe('PB-31');
        expect(ticketFromQuery(' pb31 ', null)).toBe('PB-31');
        expect(ticketFromQuery('pb 031', null)).toBe('PB-31');
    });

    it('names a ticket by number on a project board', () => {
        expect(ticketFromQuery('31', 'PB')).toBe('PB-31');
    });

    it('names nothing for a bare number on the all-projects board', () => {
        expect(ticketFromQuery('31', null)).toBeNull();
        expect(ticketFromQuery('31', '')).toBeNull();
    });

    it('names nothing for several tickets or other text', () => {
        expect(ticketFromQuery('31 34', 'PB')).toBeNull();
        expect(ticketFromQuery('export', 'PB')).toBeNull();
        expect(ticketFromQuery('', 'PB')).toBeNull();
    });
});
