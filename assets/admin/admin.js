document.addEventListener( 'click', function ( event ) {
	var button = event.target.closest( '[data-site-switchboard-confirm]' );
	if ( ! button || button.getAttribute( 'data-site-switchboard-armed' ) === '1' ) {
		return;
	}
	event.preventDefault();

	var label = button.textContent;
	var note = document.createElement( 'span' );
	note.className = 'site-switchboard-confirm-note';
	note.setAttribute( 'role', 'alert' );
	note.textContent = button.getAttribute( 'data-site-switchboard-confirm' );
	button.insertAdjacentElement( 'afterend', note );
	button.setAttribute( 'data-site-switchboard-armed', '1' );
	button.textContent = ( window.siteSwitchboardAdmin && window.siteSwitchboardAdmin.confirmLabel ) || 'Click again to confirm';
	button.focus();

	setTimeout( function () {
		button.removeAttribute( 'data-site-switchboard-armed' );
		button.textContent = label;
		note.remove();
	}, 8000 );
} );

document.addEventListener( 'input', function ( event ) {
	var count = document.querySelector( '[data-site-switchboard-count="' + event.target.id + '"]' );
	if ( ! event.target.id || ! count ) {
		return;
	}
	var length = Array.from( event.target.value.trim() ).length;
	count.firstElementChild.textContent = length.toLocaleString();
	count.classList.toggle( 'is-over', length > Number( count.getAttribute( 'data-max' ) ) );
} );
