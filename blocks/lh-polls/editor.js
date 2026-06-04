( function ( blocks, element, blockEditor, components, i18n, apiFetch ) {
	'use strict';

	const { registerBlockType }                       = blocks;
	const { createElement: el, useState, useEffect } = element;
	const { InspectorControls }                       = blockEditor;
	const { PanelBody, SelectControl, Placeholder, Spinner } = components;
	const { __ }                                      = i18n;

	registerBlockType( 'lh-polls/poll', {
		title:       __( 'Poll', 'lh-polls' ),
		description: __( 'Embed a poll.', 'lh-polls' ),
		category:    'widgets',
		icon:        'chart-bar',
		supports:    { html: false },
		attributes:  { pollId: { type: 'number', default: 0 } },

		edit: function ( { attributes, setAttributes } ) {
			const { pollId }              = attributes;
			const [ polls, setPolls ]     = useState( null );
			const [ loading, setLoading ] = useState( true );

			useEffect( function () {
				apiFetch( { path: '/wp/v2/lh_poll?per_page=100&status=publish' } )
					.then( function ( data ) { setPolls( data ); setLoading( false ); } )
					.catch( function () { setPolls( [] ); setLoading( false ); } );
			}, [] );

			if ( loading ) {
				return el( Placeholder, { label: __( 'Poll', 'lh-polls' ) }, el( Spinner ) );
			}

			if ( ! polls || ! polls.length ) {
				return el( Placeholder, {
					label:        __( 'Poll', 'lh-polls' ),
					instructions: __( 'No polls found. Create a poll first.', 'lh-polls' ),
				} );
			}

			const options = [
				{ label: __( '— Select a poll —', 'lh-polls' ), value: 0 },
				...polls.map( p => ( { label: p.title.rendered, value: p.id } ) ),
			];

			const selectedPoll = polls.find( p => p.id === pollId );

			return el(
				'div', { className: 'lh-poll-editor-preview' },
				el( InspectorControls, null,
					el( PanelBody, { title: __( 'Poll Settings', 'lh-polls' ) },
						el( SelectControl, {
							label:    __( 'Select Poll', 'lh-polls' ),
							value:    pollId,
							options:  options,
							onChange: val => setAttributes( { pollId: parseInt( val, 10 ) } ),
						} )
					)
				),
				pollId && selectedPoll
					? el( 'p', { className: 'lh-poll-editor-preview__label' },
						__( 'Poll: ', 'lh-polls' ) + selectedPoll.title.rendered
					  )
					: el( SelectControl, {
						label:    __( 'Select Poll', 'lh-polls' ),
						value:    pollId,
						options:  options,
						onChange: val => setAttributes( { pollId: parseInt( val, 10 ) } ),
					  } )
			);
		},

		save: function () { return null; },
	} );

} )(
	window.wp.blocks,
	window.wp.element,
	window.wp.blockEditor,
	window.wp.components,
	window.wp.i18n,
	window.wp.apiFetch
);
