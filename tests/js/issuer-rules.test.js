import { describe, it, expect } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const issuer = require( '../../assets/js/issuer.js' );

/*
 * The issuer's own rules, apart from its screens (#802): the timings it
 * keeps, the patterns an address and a name must match to be sent, and the
 * accents its keyboard composes. Each pins a decision, so a change to one is
 * a change somebody made on purpose.
 */
describe( 'the issuer\'s timings (#802)', () => {
	it( 'keeps the intervals the issuer was designed around', () => {
		expect( issuer.POLL_EVERY ).toBe( 30000 );
		expect( issuer.SIGNAL_EVERY ).toBe( 5000 );
		expect( issuer.OFFLINE_AFTER ).toBe( 30000 );
		expect( issuer.RETRY_STEP ).toBe( 5000 );
		expect( issuer.RETRY_MAX ).toBe( 30000 );
		expect( issuer.CACHE_MAX_AGE ).toBe( 12 * 3600 * 1000 );
		expect( issuer.IDLE_STEPS ).toBe( 45000 );
	} );

	it( 'keeps its closed state under its own key', () => {
		expect( issuer.CACHE_KEY ).toBe( 'waitcast-issuer-state' );
	} );
} );

describe( 'an address the site will accept (#802)', () => {
	const { isEmail } = issuer;

	it( 'takes a whole address, with one dotted domain or more', () => {
		expect( isEmail( 'a@b.co' ) ).toBe( true );
		expect( isEmail( 'ana.souza@mail.example.org' ) ).toBe( true );
	} );

	it( 'refuses an address with anything before or after it', () => {
		expect( isEmail( ' ana@example.org' ) ).toBe( false );
		expect( isEmail( 'ana@example.org ' ) ).toBe( false );
		expect( isEmail( 'x ana@example.org' ) ).toBe( false );
		expect( isEmail( 'ana@example.org x' ) ).toBe( false );
	} );

	it( 'refuses a second @, a space or an empty part', () => {
		expect( isEmail( 'ana@b@example.org' ) ).toBe( false );
		expect( isEmail( '@example.org' ) ).toBe( false );
		expect( isEmail( 'ana@.org' ) ).toBe( false );
		expect( isEmail( 'ana@example.' ) ).toBe( false );
		expect( isEmail( 'ana@example..org' ) ).toBe( false );
		expect( isEmail( 'ana@exa mple.org' ) ).toBe( false );
		expect( isEmail( 'ana@example.o rg' ) ).toBe( false );
		expect( isEmail( 'ana@example.o@rg' ) ).toBe( false );
		expect( isEmail( 'an a@example.org' ) ).toBe( false );
	} );

	it( 'reads nothing as no address', () => {
		expect( isEmail( null ) ).toBe( false );
		expect( isEmail( undefined ) ).toBe( false );
	} );
} );

describe( 'a full name as the site requires it (#802)', () => {
	const { isFullName } = issuer;

	it( 'takes words of several letters, each starting with one', () => {
		expect( isFullName( 'Ana Maria Souza' ) ).toBe( true );
		expect( isFullName( 'Ana Souza-Lima' ) ).toBe( true );
		expect( isFullName( 'Ana O\'Neil' ) ).toBe( true );
	} );

	it( 'refuses a word that is not letters, wherever it is', () => {
		expect( isFullName( '1Ana Souza' ) ).toBe( false );
		expect( isFullName( 'Ana1 Souza' ) ).toBe( false );
		expect( isFullName( 'Ana Souza1' ) ).toBe( false );
		expect( isFullName( 'Ana 1Souza' ) ).toBe( false );
		expect( isFullName( 'Ana Souza!' ) ).toBe( false );
	} );
} );

describe( 'the accents the name keyboard composes (#802)', () => {
	const { compose } = issuer;

	it( 'puts each accent on every letter it belongs on', () => {
		expect( [ 'a', 'e', 'i', 'o', 'u' ].map( ( c ) => compose( '´', c ) ).join( '' ) ).toBe( 'áéíóú' );
		expect( [ 'a', 'o', 'n' ].map( ( c ) => compose( '~', c ) ).join( '' ) ).toBe( 'ãõñ' );
		expect( [ 'a', 'e', 'o' ].map( ( c ) => compose( '^', c ) ).join( '' ) ).toBe( 'âêô' );
	} );

	it( 'leaves a letter the accent does not go on', () => {
		expect( compose( '^', 'i' ) ).toBe( 'i' );
		expect( compose( '´', 'n' ) ).toBe( 'n' );
	} );
} );

describe( 'the steps of a booking and a mask (#802)', () => {
	it( 'asks for a calendar only when there are several', () => {
		expect( issuer.bookSteps( 2 ) ).toEqual( [ 'calendar', 'day', 'slot', 'name', 'email', 'document', 'consent' ] );
		expect( issuer.bookSteps( 1 ) ).toEqual( [ 'day', 'slot', 'name', 'email', 'document', 'consent' ] );
	} );

	it( 'hands out a copy, so a caller cannot change the next booking\'s steps', () => {
		issuer.bookSteps( 2 ).push( 'extra' );
		expect( issuer.bookSteps( 2 ) ).toHaveLength( 7 );
	} );

	it( 'masks nothing as nothing', () => {
		expect( issuer.mask( null ) ).toBe( '' );
		expect( issuer.mask( '123' ) ).toBe( '•••' );
	} );
} );

describe( 'an access entry\'s steps and the e-mail keyboard (#802)', () => {
	it( 'asks for each field it is set to ask, document first and entry last', () => {
		const fields = { document: 'required', email: 'optional', photo: 'required' };
		expect( issuer.accessSteps( { fields }, true ) ).toEqual( [ 'document', 'name', 'email', 'photo', 'entry' ] );
		expect( issuer.accessSteps( { fields: { email: 'required' } }, false ) ).toEqual( [ 'email', 'entry' ] );
		expect( issuer.accessSteps( { fields: { photo: 'off' } }, false ) ).toEqual( [ 'entry' ] );
	} );

	it( 'lays the e-mail keyboard out in its four rows', () => {
		expect( issuer.EMAIL_ROWS ).toEqual( [ '1234567890', 'qwertyuiop', 'asdfghjkl.', 'zxcvbnm_-' ] );
	} );
} );

describe( 'the wait words (#802)', () => {
	it( 'says nothing when the site sends no estimate at all', () => {
		const strings = { noWait: 'No wait', waitAbout: 'About %d min' };
		expect( issuer.waitText( { ahead: 3 }, strings ) ).toBe( '' );
		expect( issuer.waitText( { ahead: 3, minutes: undefined }, strings ) ).toBe( '' );
	} );
} );
