/* Keep support preferences on this WordPress site. */
(function (browser, document) {
	'use strict';

	const config = browser.tallyquaySupport;
	delete browser.tallyquaySupport;
	const header = document.getElementById('tallyquay-support-link');
	if (!config || !header) {
		return;
	}
	const url = new URL(config.url, browser.location.href);
	if (url.origin !== browser.location.origin) {
		return;
	}

	const card = document.getElementById('tallyquay-support-card');
	let closed = false;

	async function record(event, nonce) {
		try {
			const response = await browser.fetch(url.href, {
				method: 'POST',
				mode: 'same-origin',
				keepalive: true,
				body: new URLSearchParams({ action: config.action, nonce, event })
			});
			return response.ok ? await response.json() : null;
		} catch (error) {
			return null;
		}
	}

	function hideCard() {
		closed = true;
		if (card && !card.hidden) {
			if (card.contains(document.activeElement)) {
				header.focus();
			}
			card.hidden = true;
		}
	}

	function support(event) {
		if (!event.defaultPrevented) {
			hideCard();
			record('click', config.choiceNonce);
		}
	}

	for (const link of document.querySelectorAll('a[data-tallyquay-support]')) {
		link.addEventListener('click', support);
		link.addEventListener('auxclick', event => {
			if (event.button === 1) {
				support(event);
			}
		});
	}

	if (card) {
		const dismiss = document.getElementById('tallyquay-support-dismiss');
		dismiss.textContent = browser.wp.i18n.__('Not now', 'tallyquay');
		dismiss.addEventListener('click', () => {
			hideCard();
			record('dismiss', config.choiceNonce);
		});
	}

	if (config.event) {
		record(config.event, config.eventNonce).then(reply => {
			if (card && !closed && reply && reply.success && reply.data.show) {
				card.hidden = false;
			}
		});
	}
}(window, document));
