// Store that the administrator closed a notice of the plugin that is not to be shown again: the close button is the one of
// WordPress, the notice carries its AJAX action and the nonce.
document.addEventListener('click', event => {
	const button = event.target.closest('.yespoDismissibleNotice .notice-dismiss');
	if (!button) return;

	const notice = button.closest('.yespoDismissibleNotice');
	const data = new FormData();
	data.append('action', notice.dataset.action);
	data.append(notice.dataset.action + '_nonce', notice.dataset.nonce);

	// keepalive: the request is not lost when another page is opened right away
	fetch(window.ajaxurl, { method: 'POST', credentials: 'same-origin', keepalive: true, body: data });
});
