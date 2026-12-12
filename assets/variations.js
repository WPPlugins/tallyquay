/* global ajaxurl */
(() => {
	const button = document.getElementById('tallyquay-more-variations');
	const select = document.getElementById('tallyquay-adjust-variation');
	const error = document.getElementById('tallyquay-variation-error');
	if (!button || !select || !error) {
		return;
	}

	button.addEventListener('click', async () => {
		button.disabled = true;
		error.hidden = true;
		const url = new URL(ajaxurl, window.location.href);
		url.search = new URLSearchParams({
			action: 'tallyquay_variations',
			product: button.dataset.product,
			_ajax_nonce: button.dataset.nonce,
			after: button.dataset.after
		});
		try {
			const response = await fetch(url);
			const result = await response.json();
			if (!response.ok || !result.success) {
				throw new Error('Variation page unavailable');
			}
			const existing = new Set(Array.from(select.options, option => option.value));
			for (const { id, label } of result.data.options) {
				if (!existing.has(String(id))) {
					select.add(new Option(label, id));
				}
			}
			button.dataset.after = result.data.next;
			if (!result.data.next) {
				select.focus();
				button.hidden = true;
			}
		} catch {
			error.hidden = false;
		} finally {
			button.disabled = false;
		}
	});
})();
