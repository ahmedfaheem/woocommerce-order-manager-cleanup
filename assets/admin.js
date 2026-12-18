jQuery(function ($) {
	var busy = false, summary = null;

	function months() {
		var v = $('#womc-months').val();
		return v === 'custom' ? parseInt($('#womc-custom').val(), 10) || 0 : parseInt(v, 10);
	}
	function post(action, data) {
		return $.post(WOMC.ajax, $.extend({ action: action, nonce: WOMC.nonce }, data));
	}
	function err(r) {
		return (r && r.data && r.data.message) ? r.data.message : 'Request failed.';
	}
	function xerr(xhr) { return 'Request failed (HTTP ' + xhr.status + '): ' + (xhr.responseText || xhr.statusText || '').replace(/<[^>]*>/g, ' ').substring(0, 400); }
	function esc(s) { return $('<div>').text(s).html(); }
	function bar(sel, done, total) {
		$(sel).show().find('span').css('width', (total ? Math.min(100, Math.round(done / total * 100)) : 0) + '%');
	}

	function refresh() {
		var m = months();
		if (m < 1 || m > 120) { $('#womc-cutoff').text('Enter 1-120'); return; }
		post('womc_summary', { months: m }).done(function (r) {
			if (!r.success) { $('#womc-cutoff').text(err(r)); return; }
			summary = r.data;
			$('#womc-cutoff').text(summary.cutoff);
			$('#womc-total, #womc-affected').text(summary.total);
			var rows = '';
			$.each(summary.by_status, function (i, s) { rows += '<tr><td>' + esc(s.label) + '</td><td>' + s.count + '</td></tr>'; });
			$('#womc-status-table tbody').html(rows || '<tr><td colspan="2">No old orders.</td></tr>');
			$('#womc-export-btn').prop('disabled', summary.total === 0);
			var ok = summary.total > 0 && summary.export_ready;
			$('#womc-delete-btn').prop('disabled', !ok);
			$('#womc-delete-gate').text(summary.total === 0 ? 'No old orders.' :
				(ok ? 'Export verified for this period. Deletion is unlocked.' : 'Locked: run a successful export for this period first.'));
			$('#womc-confirm').hide();
		}).fail(function (xhr) {
			$('#womc-cutoff').text('Request failed (HTTP ' + xhr.status + '): ' + (xhr.responseText || '').substring(0, 300));
		});
	}

	$('#womc-months').on('change', function () {
		$('#womc-custom').toggle($(this).val() === 'custom');
		refresh();
	});
	$('#womc-custom').on('change', refresh);

	/* Export */
	$('#womc-export-btn').on('click', function () {
		if (busy) return;
		busy = true;
		var $b = $(this).prop('disabled', true), $res = $('#womc-export-result').html('');
		post('womc_export_start', { months: months() }).done(function (r) {
			if (!r.success) { busy = false; $b.prop('disabled', false); $res.html('<p class="bad">' + esc(err(r)) + '</p>'); return; }
			var token = r.data.token;
			(function step() {
				post('womc_export_batch', { token: token }).done(function (x) {
					if (!x.success) { busy = false; $b.prop('disabled', false); $res.html('<p class="bad">' + esc(err(x)) + '</p>'); return; }
					bar('#womc-export-bar', x.data.processed, x.data.total);
					if (!x.data.done) { step(); return; }
					busy = false; $b.prop('disabled', false);
					$res.html('<p class="ok"><strong>Exported ' + x.data.processed + ' orders.</strong> <a class="button" href="' + x.data.download + '">Download CSV</a></p>');
					window.location.href = x.data.download;
					refresh();
				}).fail(function (xhr) { busy = false; $b.prop('disabled', false); $res.html('<p class="bad">' + esc(xerr(xhr)) + '</p>'); });
			})();
		}).fail(function (xhr) { busy = false; $b.prop('disabled', false); $res.html('<p class="bad">' + esc(xerr(xhr)) + '</p>'); });
	});

	/* Delete */
	$('#womc-delete-btn').on('click', function () {
		if (!summary) return;
		$('#womc-confirm-count').text(summary.total);
		$('#womc-confirm-cutoff').text(summary.cutoff);
		$('#womc-confirm-check').prop('checked', false);
		$('#womc-confirm-text').val('');
		$('#womc-confirm-btn').prop('disabled', true);
		$('#womc-confirm').show();
	});
	$('#womc-cancel-btn').on('click', function () { $('#womc-confirm').hide(); });
	$('#womc-confirm-check, #womc-confirm-text').on('input change', function () {
		$('#womc-confirm-btn').prop('disabled', !($('#womc-confirm-check').is(':checked') && $('#womc-confirm-text').val() === 'DELETE'));
	});

	$('#womc-confirm-btn').on('click', function () {
		if (busy) return;
		busy = true;
		$('#womc-confirm').hide();
		$('#womc-delete-btn').prop('disabled', true);
		var $res = $('#womc-delete-result').html(''), $p = $('#womc-delete-progress').text('Startingâ€¦');
		function fail(msg) { busy = false; $p.text(''); $res.html('<p class="bad">' + esc(msg) + '</p>'); refresh(); }
		post('womc_delete_start', { months: months(), confirm: $('#womc-confirm-text').val() }).done(function (r) {
			if (!r.success) { fail(err(r)); return; }
			var token = r.data.token;
			(function step() {
				post('womc_delete_batch', { token: token }).done(function (x) {
					if (!x.success) { fail(err(x)); return; }
					var d = x.data, n = d.deleted + d.failed;
					bar('#womc-delete-bar', n, d.total);
					$p.text('Processed ' + n + ' / ' + d.total + ' (deleted ' + d.deleted + ', failed ' + d.failed + ')');
					if (!d.done) { step(); return; }
					busy = false;
					bar('#womc-delete-bar', d.total, d.total);
					$res.html('<div class="notice notice-' + (d.failed ? 'warning' : 'success') + ' inline"><p><strong>Done.</strong> Deleted: ' + d.deleted +
						' &mdash; Failed: ' + d.failed + (d.failed ? ' (IDs: ' + esc(d.failed_ids.join(', ')) + ')' : '') + '</p></div>');
					refresh();
				}).fail(function (xhr) { fail(xerr(xhr)); });
			})();
		}).fail(function (xhr) { fail(xerr(xhr)); });
	});

	refresh();
});
