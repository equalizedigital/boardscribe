import { getPaginationLabel, defaultRenderPagination } from '../../../src/js/defaults/renderPagination';

/**
 * PRO-1756: every instance's pagination <nav> needs a distinct accessible
 * name, so several tables on one page don't expose identical landmarks.
 *
 * @param {number} count - How many instance wrappers to mount.
 * @return {HTMLElement[]} Each wrapper's pagination container.
 */
function mount( count ) {
	document.body.innerHTML = '';
	const elements = [];
	for ( let i = 0; i < count; i++ ) {
		const wrap = document.createElement( 'div' );
		wrap.className = 'edbs-boardscribe-wrap';
		const pagination = document.createElement( 'div' );
		wrap.appendChild( pagination );
		document.body.appendChild( wrap );
		elements.push( pagination );
	}
	return elements;
}

describe( 'getPaginationLabel', () => {
	it( 'is a specific, unnumbered name for a single instance', () => {
		const [ el ] = mount( 1 );
		expect( getPaginationLabel( el ) ).toBe( 'Meeting table pagination' );
	} );

	it( 'numbers each instance in document order when there are several', () => {
		const els = mount( 3 );
		expect( els.map( getPaginationLabel ) ).toEqual( [
			'Meeting table 1 pagination',
			'Meeting table 2 pagination',
			'Meeting table 3 pagination',
		] );
	} );

	it( 'falls back to the unnumbered name outside a wrapper', () => {
		expect( getPaginationLabel( document.createElement( 'div' ) ) ).toBe( 'Meeting table pagination' );
	} );
} );

describe( 'defaultRenderPagination', () => {
	it( 'puts the label on the nav', () => {
		const els = mount( 2 );
		defaultRenderPagination( { max_num_pages: 3, current_page: 1 }, {}, els[ 1 ], () => {} );
		expect( els[ 1 ].querySelector( 'nav' ).getAttribute( 'aria-label' ) ).toBe( 'Meeting table 2 pagination' );
	} );
} );
