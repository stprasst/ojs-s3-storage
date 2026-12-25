{**
 * plugins/generic/s3Storage/templates/settingsForm.tpl
 *
 * Copyright (c) 2026 Stefanus Eko Prasetyo
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * s3Storage plugin settings: bucket configuration, CORS self-test,
 * migration (with pause, CSV error export, and verified local cleanup),
 * reverse restore (S3 -> local), and storage health / orphan audit.
 *}
<style>
	.s3StorageLogBox {ldelim}
		max-height: 200px;
		overflow-y: auto;
		background: #fafafa;
		border: 1px solid #ddd;
		padding: 8px;
		font-size: 11px;
		line-height: 1.45;
		color: #a00;
		margin: 8px 0;
		white-space: pre-wrap;
		word-break: break-all;
	{rdelim}
	.s3StorageCorsBox {ldelim}
		margin: 10px 0 14px 0;
		padding: 10px 12px;
		background: #f7f9fc;
		border: 1px solid #d5e1f2;
		border-radius: 3px;
	{rdelim}
	.s3StorageCorsCode {ldelim}
		max-height: 180px;
		overflow-y: auto;
		background: #fff;
		border: 1px solid #dde3ec;
		padding: 8px;
		font-size: 11px;
		margin: 6px 0;
	{rdelim}
	.s3StorageAuditTable {ldelim}
		width: 100%;
		border-collapse: collapse;
		margin: 8px 0;
		font-size: 13px;
	{rdelim}
	.s3StorageAuditTable th, .s3StorageAuditTable td {ldelim}
		text-align: left;
		padding: 5px 8px;
		border-bottom: 1px solid #e5e5e5;
	{rdelim}
	.s3StorageWarnText {ldelim}
		color: #b45309;
		font-weight: bold;
	{rdelim}
	.s3StorageOkText {ldelim}
		color: #15803d;
		font-weight: bold;
	{rdelim}
	.s3StorageErrText {ldelim}
		color: #b91c1c;
		font-weight: bold;
	{rdelim}
	.s3StorageActions {ldelim}
		margin-top: 8px;
		display: flex;
		flex-wrap: wrap;
		gap: 6px;
		align-items: center;
	{rdelim}
	.s3StorageSubSection {ldelim}
		margin-top: 14px;
		padding-top: 12px;
		border-top: 1px solid #e5e5e5;
	{rdelim}
	.s3StorageProgress {ldelim}
		position: relative;
		width: 100%;
		height: 24px;
		background: #eaeef2;
		border: 1px solid #d0d7de;
		border-radius: 3px;
		overflow: hidden;
		margin: 6px 0;
	{rdelim}
	.s3StorageProgressFill {ldelim}
		position: absolute;
		top: 0;
		left: 0;
		bottom: 0;
		background: #006798;
		opacity: 0.22;
		transition: width 0.2s ease;
	{rdelim}
	.s3StorageProgressLabel {ldelim}
		position: relative;
		z-index: 1;
		display: block;
		line-height: 24px;
		padding: 0 10px;
		font-size: 12px;
		font-weight: 600;
		color: #222;
		white-space: nowrap;
	{rdelim}
</style>

<script>
	$(function() {ldelim}
		var $form = $('#s3StorageSettingsForm');

		// Attach the form handler for saving settings.
		$form.pkpHandler('$.pkp.controllers.form.AjaxFormHandler');

		function field(name) {ldelim}
			return $form.find('[name="' + name + '"]');
		{rdelim}

		function formCredentialsPayload() {ldelim}
			return {ldelim}
				's3_endpoint': field('endpoint').val(),
				's3_region': field('region').val(),
				's3_bucket': field('bucket').val(),
				's3_accessKeyId': field('accessKeyId').val(),
				's3_secretAccessKey': field('secretAccessKey').val(),
				's3_usePathStyle': field('usePathStyle').is(':checked') ? 1 : 0,
				's3_keyPrefix': field('keyPrefix').val(),
				's3_verifySsl': field('verifySsl').is(':checked') ? 1 : 0,
				'csrfToken': field('csrfToken').val()
			{rdelim};
		{rdelim}

		// Track unsaved changes so migration warns if user modified settings without saving.
		var settingsDirty = false;
		$form.on('change input', 'input, select', function() {ldelim}
			if (this.name && this.name !== 'csrfToken') {ldelim}
				settingsDirty = true;
				$('#s3StorageUnsavedHint').show();
			{rdelim}
		{rdelim});

		// Toggle mode-specific option panels & CORS helper visibility.
		function syncModeVisibility() {ldelim}
			var storageMode = field('storageMode').val();
			$('#s3StorageBackupOptions').toggle(storageMode === 'backup');
			$('#s3StorageOffloadOptions').toggle(storageMode === 'offload');
			var hasMirrorQueue = Number($('#s3StorageMirrorQueueCount').attr('data-count') || 0) > 0;
			$('#s3StorageMirrorQueueBox').toggle(storageMode === 'backup' || hasMirrorQueue);

			var serveMode = field('serveMode').val();
			if (storageMode === 'offload' && (serveMode === 'presigned' || serveMode === 'redirect')) {ldelim}
				$('#s3StorageCorsBox').show();
			{rdelim} else {ldelim}
				$('#s3StorageCorsBox').hide();
			{rdelim}
		{rdelim}
		field('storageMode').on('change', syncModeVisibility);
		field('serveMode').on('change', syncModeVisibility);
		syncModeVisibility();

		// Retry failed Active Backup (Mirror) queue.
		$('#s3StorageRetryMirrorBtn').on('click', function() {ldelim}
			var url = '{url router=\PKP\core\PKPApplication::ROUTE_COMPONENT op="manage" category="generic" plugin=$pluginName verb="retryMirrorQueue" escape=false}';
			$('#s3StorageRetryMirrorBtn, #s3StorageClearMirrorBtn').prop('disabled', true);
			$('#s3StorageMirrorQueueStatus').attr('class', '').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.mirror.retrying"}');
			$.post(url, {ldelim} 'csrfToken': field('csrfToken').val() {rdelim}, function(json) {ldelim}
				$('#s3StorageRetryMirrorBtn, #s3StorageClearMirrorBtn').prop('disabled', false);
				if (!json || !json.status || !json.content) {ldelim}
					$('#s3StorageMirrorQueueStatus').attr('class', 's3StorageErrText').text((json && json.content) ? json.content : '{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.requestError"}');
					return;
				{rdelim}
				var r = json.content;
				var rem = Number(r.remaining) || 0;
				$('#s3StorageMirrorQueueCount').attr('data-count', rem).text(rem)
					.toggleClass('s3StorageErrText', rem > 0)
					.toggleClass('s3StorageOkText', rem === 0);
				$('#s3StorageMirrorQueueStatus')
					.attr('class', rem === 0 ? 's3StorageOkText' : 's3StorageWarnText')
					.text('{translate|escape:"javascript" key="plugins.generic.s3Storage.mirror.retryResult"} ' +
						'{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.uploaded"}: ' + (Number(r.succeeded) || 0) +
						', {translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.errors"}: ' + (Number(r.failed) || 0) +
						', {translate|escape:"javascript" key="plugins.generic.s3Storage.mirror.remaining"}: ' + rem);
				if (r.items && r.items.length) {ldelim}
					var lines = r.items.map(function(it) {ldelim}
						return it.path + ' (attempts: ' + it.attempts + (it.lastAttempt ? ', ' + it.lastAttempt : '') + ') — ' + it.error;
					{rdelim}).join('\n');
					$('#s3StorageMirrorQueueLog').text(lines).show();
					$('#s3StorageRetryMirrorBtn, #s3StorageClearMirrorBtn').show();
				{rdelim} else {ldelim}
					$('#s3StorageMirrorQueueLog').hide().empty();
					$('#s3StorageRetryMirrorBtn, #s3StorageClearMirrorBtn').hide();
				{rdelim}
			{rdelim}, 'json').fail(function() {ldelim}
				$('#s3StorageRetryMirrorBtn, #s3StorageClearMirrorBtn').prop('disabled', false);
				$('#s3StorageMirrorQueueStatus').attr('class', 's3StorageErrText').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.requestError"}');
			{rdelim});
			return false;
		{rdelim});

		$('#s3StorageClearMirrorBtn').on('click', function() {ldelim}
			if (!window.confirm('{translate|escape:"javascript" key="plugins.generic.s3Storage.mirror.clearConfirm"}')) {ldelim}
				return false;
			{rdelim}
			var url = '{url router=\PKP\core\PKPApplication::ROUTE_COMPONENT op="manage" category="generic" plugin=$pluginName verb="clearMirrorQueue" escape=false}';
			$.post(url, {ldelim} 'csrfToken': field('csrfToken').val() {rdelim}, function(json) {ldelim}
				if (json && json.status) {ldelim}
					$('#s3StorageMirrorQueueCount').attr('data-count', 0).text('0').removeClass('s3StorageErrText').addClass('s3StorageOkText');
					$('#s3StorageMirrorQueueLog').hide().empty();
					$('#s3StorageRetryMirrorBtn, #s3StorageClearMirrorBtn').hide();
					$('#s3StorageMirrorQueueStatus').attr('class', 's3StorageOkText').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.mirror.cleared"}');
				{rdelim}
			{rdelim}, 'json');
			return false;
		{rdelim});

		// Copy CORS JSON to clipboard.
		$('#s3StorageCopyCorsBtn').on('click', function() {ldelim}
			var txt = $('#s3StorageCorsJson').text();
			var $status = $('#s3StorageCorsResult');
			if (navigator.clipboard && navigator.clipboard.writeText) {ldelim}
				navigator.clipboard.writeText(txt).then(function() {ldelim}
					$status.attr('class', 's3StorageOkText').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.cors.copied"}');
				{rdelim});
			{rdelim} else {ldelim}
				var $tmp = $('<textarea>').val(txt).appendTo('body').select();
				document.execCommand('copy');
				$tmp.remove();
				$status.attr('class', 's3StorageOkText').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.cors.copied"}');
			{rdelim}
			return false;
		{rdelim});

		// Live browser CORS self-test (tests cross-origin fetch + Range header).
		$('#s3StorageTestCorsBtn').on('click', function() {ldelim}
			var prepUrl = '{url router=\PKP\core\PKPApplication::ROUTE_COMPONENT op="manage" category="generic" plugin=$pluginName verb="testCors" escape=false}';
			var cleanupUrl = '{url router=\PKP\core\PKPApplication::ROUTE_COMPONENT op="manage" category="generic" plugin=$pluginName verb="cleanupCorsProbe" escape=false}';
			var $res = $('#s3StorageCorsResult');
			$res.attr('class', '').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.cors.testing"}');

			function cleanupProbe(probeKey) {ldelim}
				if (!probeKey) {ldelim} return; {rdelim}
				var payload = formCredentialsPayload();
				payload.probeKey = probeKey;
				$.post(cleanupUrl, payload);
			{rdelim}

			$.post(prepUrl, formCredentialsPayload(), function(json) {ldelim}
				if (!json || !json.status || !json.content || !json.content.ok || !json.content.url) {ldelim}
					var msg = (json && json.content && json.content.message) ? json.content.message : '{translate|escape:"javascript" key="plugins.generic.s3Storage.test.fail"}';
					$res.attr('class', 's3StorageErrText').text(msg);
					return;
				{rdelim}
				var presignedUrl = json.content.url;
				var probeKey = json.content.probeKey || '';
				fetch(presignedUrl, {ldelim}
					method: 'GET',
					mode: 'cors',
					headers: {ldelim} 'Range': 'bytes=0-0' {rdelim}
				{rdelim}).then(function(resp) {ldelim}
					cleanupProbe(probeKey);
					if (resp.ok || resp.status === 206) {ldelim}
						$res.attr('class', 's3StorageOkText').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.cors.ok"}');
					{rdelim} else {ldelim}
						$res.attr('class', 's3StorageErrText').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.cors.httpError"} (HTTP ' + resp.status + ')');
					{rdelim}
				{rdelim}).catch(function() {ldelim}
					cleanupProbe(probeKey);
					$res.attr('class', 's3StorageErrText').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.cors.blocked"}');
				{rdelim});
			{rdelim}, 'json').fail(function(xhr) {ldelim}
				$res.attr('class', 's3StorageErrText').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.test.fail"} (HTTP ' + (xhr && xhr.status ? xhr.status : '?') + ')');
			{rdelim});
			return false;
		{rdelim});

		// Provider presets fill in endpoint + region + path style.
		field('s3StorageProvider').on('change', function() {ldelim}
			var presets = {ldelim}
				'cloudflare_r2': {ldelim} endpoint: '', region: 'auto', pathStyle: true {rdelim},
				'aws_s3': {ldelim} endpoint: 'https://s3.us-east-1.amazonaws.com', region: 'us-east-1', pathStyle: false {rdelim},
				'wasabi': {ldelim} endpoint: 'https://s3.wasabisys.com', region: 'us-east-1', pathStyle: true {rdelim},
				'do_spaces': {ldelim} endpoint: 'https://sgp1.digitaloceanspaces.com', region: 'sgp1', pathStyle: true {rdelim},
				'minio': {ldelim} endpoint: 'http://127.0.0.1:9000', region: 'us-east-1', pathStyle: true {rdelim},
				'custom': {ldelim} endpoint: '', region: 'auto', pathStyle: true {rdelim}
			{rdelim};
			var preset = presets[$(this).val()];
			if (preset === undefined) {ldelim} return; {rdelim}
			if (preset.endpoint) {ldelim} field('endpoint').val(preset.endpoint); {rdelim}
			field('region').val(preset.region);
			field('usePathStyle').prop('checked', preset.pathStyle);
		{rdelim});

		// Test connection against the values currently in the form.
		$('#s3StorageTestBtn').on('click', function() {ldelim}
			var url = '{url router=\PKP\core\PKPApplication::ROUTE_COMPONENT op="manage" category="generic" plugin=$pluginName verb="test" escape=false}';
			var notify = $('#s3StorageTestResult');
			notify.removeClass('isTranslatedContent s3StorageOkText s3StorageErrText').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.test.running"}');
			$.post(url, formCredentialsPayload(), function(json) {ldelim}
				if (json && json.content && typeof json.content === 'object' && json.content.message) {ldelim}
					notify.addClass(json.content.ok ? 's3StorageOkText' : 's3StorageErrText').text(json.content.message);
				{rdelim} else if (json && json.content) {ldelim}
					notify.text(String(json.content));
				{rdelim} else {ldelim}
					notify.addClass('s3StorageErrText').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.test.fail"}');
				{rdelim}
			{rdelim}, 'json').fail(function(xhr) {ldelim}
				notify.addClass('s3StorageErrText').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.test.fail"} (HTTP ' + (xhr && xhr.status ? xhr.status : '?') + ')');
			{rdelim});
			return false;
		{rdelim});

		// Shared busy-task state across migration, local cleanup, and reverse restore
		var activeTask = null;
		var pauseRequested = false;

		function setTaskActive(taskName) {ldelim}
			activeTask = taskName;
			pauseRequested = false;
			var busy = (taskName !== null);
			$('#s3StorageMigrateBtn, #s3StorageMigrateResetBtn, #s3StorageCleanLocalBtn, #s3StorageCleanLocalResetBtn, #s3StorageRestoreBtn, #s3StorageRestoreResetBtn, #s3StorageAuditBtn, #s3StorageDeleteOrphansBtn')
				.prop('disabled', busy);
			$('#s3StoragePauseBtn').toggle(taskName === 'migrate').prop('disabled', false);
			$('#s3StorageCleanPauseBtn').toggle(taskName === 'clean').prop('disabled', false);
			$('#s3StorageRestorePauseBtn').toggle(taskName === 'restore').prop('disabled', false);
		{rdelim}

		$('#s3StoragePauseBtn, #s3StorageCleanPauseBtn, #s3StorageRestorePauseBtn').on('click', function() {ldelim}
			pauseRequested = true;
			$(this).prop('disabled', true);
			return false;
		{rdelim});

		// --- 1. Upload Migration Loop (Local -> Bucket) ---
		function s3MigrateLoop() {ldelim}
			if (pauseRequested) {ldelim}
				setTaskActive(null);
				$('#s3StorageMigrateStatus').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.paused"}');
				return;
			{rdelim}
			var url = '{url router=\PKP\core\PKPApplication::ROUTE_COMPONENT op="manage" category="generic" plugin=$pluginName verb="migrateBatch" escape=false}';
			$.post(url, {ldelim} 'csrfToken': field('csrfToken').val() {rdelim}, function(json) {ldelim}
				if (!json || !json.status) {ldelim}
					setTaskActive(null);
					$('#s3StorageMigrateStatus').text((json && json.content) ? json.content : '{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.requestError"}');
					return;
				{rdelim}
				var s = json.content;
				var p = s.progress || {ldelim} total: 0, remaining: 0 {rdelim};
				var done = Math.max(0, (Number(p.total) || 0) - (Number(p.remaining) || 0));
				var total = Number(p.total) || 0;
				var pct = total > 0 ? Math.round(done * 100 / total) : 100;
				var errCount = (s.errorCount !== undefined) ? (Number(s.errorCount) || 0) : (s.errors ? s.errors.length : 0);
				$('#s3StorageProgressBar').css('width', pct + '%');
				$('#s3StorageProgressLabel').text(done + ' / ' + total + ' (' + pct + '%)');
				$('#s3StorageCounters').html(
					'{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.uploaded"}: <strong>' + (Number(s.uploaded) || 0) + '</strong> &nbsp; ' +
					'{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.inCloud"}: <strong>' + (Number(s.inCloud) || 0) + '</strong> &nbsp; ' +
					'{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.localDeleted"}: <strong>' + (Number(s.localDeleted) || 0) + '</strong> &nbsp; ' +
					'{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.errors"}: <strong>' + errCount + '</strong>'
				);
				if (s.errors && s.errors.length) {ldelim}
					var list = s.errors.map(function(e) {ldelim} return Array.isArray(e) ? e.join(' — ') : String(e); {rdelim}).join('\n');
					$('#s3StorageErrors').text(list).show();
					$('#s3StorageExportErrorsBtn').show();
				{rdelim}
				if (s.finished) {ldelim}
					setTaskActive(null);
					$('#s3StorageMigrateStatus').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.done"}');
				{rdelim} else if (pauseRequested) {ldelim}
					setTaskActive(null);
					$('#s3StorageMigrateStatus').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.paused"}');
				{rdelim} else {ldelim}
					s3MigrateLoop();
				{rdelim}
			{rdelim}, 'json').fail(function() {ldelim}
				setTaskActive(null);
				$('#s3StorageMigrateStatus').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.requestError"}');
			{rdelim});
		{rdelim}

		field('deleteLocalAfterUpload').on('change', function() {ldelim}
			if ($(this).is(':checked')) {ldelim}
				if (!window.confirm('{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.deleteLocal.confirm"}')) {ldelim}
					$(this).prop('checked', false);
				{rdelim}
			{rdelim}
		{rdelim});

		$('#s3StorageMigrateBtn').on('click', function() {ldelim}
			if (activeTask !== null) {ldelim} return false; {rdelim}
			if (settingsDirty) {ldelim}
				if (!window.confirm('{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.unsavedConfirm"}')) {ldelim}
					return false;
				{rdelim}
			{rdelim}
			if (field('deleteLocalAfterUpload').is(':checked')) {ldelim}
				if (!window.confirm('{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.deleteConfirm"}')) {ldelim}
					return false;
				{rdelim}
			{rdelim}
			setTaskActive('migrate');
			$('#s3StorageMigrateStatus').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.running"}');
			s3MigrateLoop();
			return false;
		{rdelim});

		$('#s3StorageMigrateResetBtn').on('click', function() {ldelim}
			if (activeTask !== null) {ldelim} return false; {rdelim}
			if (!window.confirm('{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.resetConfirm"}')) {ldelim}
				return false;
			{rdelim}
			var url = '{url router=\PKP\core\PKPApplication::ROUTE_COMPONENT op="manage" category="generic" plugin=$pluginName verb="migrateReset" escape=false}';
			$.post(url, {ldelim} 'csrfToken': field('csrfToken').val() {rdelim}, function() {ldelim}
				$('#s3StorageProgressBar').css('width', '0%');
				$('#s3StorageProgressLabel').text('0 / {$migrateState.total|escape} (0%)');
				$('#s3StorageCounters').empty();
				$('#s3StorageErrors').hide().empty();
				$('#s3StorageMigrateStatus').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.resetDone"}');
			{rdelim}, 'json');
			return false;
		{rdelim});

		// Export full error / missing-file CSV via POST with CSRF token.
		$('#s3StorageExportErrorsBtn, #s3StorageAuditExportBtn').on('click', function() {ldelim}
			var url = '{url router=\PKP\core\PKPApplication::ROUTE_COMPONENT op="manage" category="generic" plugin=$pluginName verb="exportErrors" escape=false}';
			var $dlForm = $('<form>', {ldelim} method: 'POST', action: url, style: 'display:none;' {rdelim});
			$dlForm.append($('<input>', {ldelim} type: 'hidden', name: 'csrfToken', value: field('csrfToken').val() {rdelim}));
			$('body').append($dlForm);
			$dlForm.trigger('submit');
			setTimeout(function() {ldelim} $dlForm.remove(); {rdelim}, 2000);
			return false;
		{rdelim});

		// --- 2. Dedicated Verify & Clean Local Copies Loop ---
		function s3CleanLoop() {ldelim}
			if (pauseRequested) {ldelim}
				setTaskActive(null);
				$('#s3StorageCleanStatus').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.paused"}');
				return;
			{rdelim}
			var url = '{url router=\PKP\core\PKPApplication::ROUTE_COMPONENT op="manage" category="generic" plugin=$pluginName verb="cleanLocalBatch" escape=false}';
			$.post(url, {ldelim} 'csrfToken': field('csrfToken').val() {rdelim}, function(json) {ldelim}
				if (!json || !json.status) {ldelim}
					setTaskActive(null);
					$('#s3StorageCleanStatus').text((json && json.content) ? json.content : '{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.requestError"}');
					return;
				{rdelim}
				var s = json.content;
				var p = s.progress || {ldelim} total: 0, remaining: 0 {rdelim};
				var done = Math.max(0, (Number(p.total) || 0) - (Number(p.remaining) || 0));
				var total = Number(p.total) || 0;
				var pct = total > 0 ? Math.round(done * 100 / total) : 100;
				$('#s3StorageCleanBar').css('width', pct + '%');
				$('#s3StorageCleanLabel').text(done + ' / ' + total + ' (' + pct + '%)');
				$('#s3StorageCleanCounters').html(
					'{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.localDeleted"}: <strong>' + (Number(s.localDeleted) || 0) + '</strong> &nbsp; ' +
					'{translate|escape:"javascript" key="plugins.generic.s3Storage.cleanLocal.noLocal"}: <strong>' + (Number(s.inCloud) || 0) + '</strong> &nbsp; ' +
					'{translate|escape:"javascript" key="plugins.generic.s3Storage.cleanLocal.skipped"}: <strong>' + (Number(s.skipped) || 0) + '</strong> &nbsp; ' +
					'{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.errors"}: <strong>' + (Number(s.errorCount) || 0) + '</strong>'
				);
				if (s.finished) {ldelim}
					setTaskActive(null);
					$('#s3StorageCleanStatus').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.cleanLocal.done"}');
				{rdelim} else if (pauseRequested) {ldelim}
					setTaskActive(null);
					$('#s3StorageCleanStatus').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.paused"}');
				{rdelim} else {ldelim}
					s3CleanLoop();
				{rdelim}
			{rdelim}, 'json').fail(function() {ldelim}
				setTaskActive(null);
				$('#s3StorageCleanStatus').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.requestError"}');
			{rdelim});
		{rdelim}

		$('#s3StorageCleanLocalBtn').on('click', function() {ldelim}
			if (activeTask !== null) {ldelim} return false; {rdelim}
			if (!window.confirm('{translate|escape:"javascript" key="plugins.generic.s3Storage.cleanLocal.confirm"}')) {ldelim}
				return false;
			{rdelim}
			setTaskActive('clean');
			$('#s3StorageCleanStatus').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.cleanLocal.running"}');
			s3CleanLoop();
			return false;
		{rdelim});

		$('#s3StorageCleanLocalResetBtn').on('click', function() {ldelim}
			if (activeTask !== null) {ldelim} return false; {rdelim}
			var url = '{url router=\PKP\core\PKPApplication::ROUTE_COMPONENT op="manage" category="generic" plugin=$pluginName verb="cleanLocalReset" escape=false}';
			$.post(url, {ldelim} 'csrfToken': field('csrfToken').val() {rdelim}, function() {ldelim}
				$('#s3StorageCleanBar').css('width', '0%');
				$('#s3StorageCleanLabel').text('0 / {$cleanState.total|escape} (0%)');
				$('#s3StorageCleanCounters').empty();
				$('#s3StorageCleanStatus').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.resetDone"}');
			{rdelim}, 'json');
			return false;
		{rdelim});

		// --- 3. Reverse Migration / Restore Loop (Bucket -> Local Disk) ---
		function s3RestoreLoop() {ldelim}
			if (pauseRequested) {ldelim}
				setTaskActive(null);
				$('#s3StorageRestoreStatus').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.paused"}');
				return;
			{rdelim}
			var url = '{url router=\PKP\core\PKPApplication::ROUTE_COMPONENT op="manage" category="generic" plugin=$pluginName verb="restoreBatch" escape=false}';
			$.post(url, {ldelim} 'csrfToken': field('csrfToken').val() {rdelim}, function(json) {ldelim}
				if (!json || !json.status) {ldelim}
					setTaskActive(null);
					$('#s3StorageRestoreStatus').text((json && json.content) ? json.content : '{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.requestError"}');
					return;
				{rdelim}
				var s = json.content;
				var p = s.progress || {ldelim} total: 0, remaining: 0 {rdelim};
				var done = Math.max(0, (Number(p.total) || 0) - (Number(p.remaining) || 0));
				var total = Number(p.total) || 0;
				var pct = total > 0 ? Math.round(done * 100 / total) : 100;
				var errCount = (s.errorCount !== undefined) ? (Number(s.errorCount) || 0) : (s.errors ? s.errors.length : 0);
				$('#s3StorageRestoreBar').css('width', pct + '%');
				$('#s3StorageRestoreLabel').text(done + ' / ' + total + ' (' + pct + '%)');
				$('#s3StorageRestoreCounters').html(
					'{translate|escape:"javascript" key="plugins.generic.s3Storage.restore.downloaded"}: <strong>' + (Number(s.downloaded) || 0) + '</strong> &nbsp; ' +
					'{translate|escape:"javascript" key="plugins.generic.s3Storage.restore.alreadyLocal"}: <strong>' + (Number(s.alreadyLocal) || 0) + '</strong> &nbsp; ' +
					'{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.errors"}: <strong>' + errCount + '</strong>'
				);
				if (s.errors && s.errors.length) {ldelim}
					var list = s.errors.map(function(e) {ldelim} return Array.isArray(e) ? e.join(' — ') : String(e); {rdelim}).join('\n');
					$('#s3StorageRestoreErrors').text(list).show();
				{rdelim}
				if (s.finished) {ldelim}
					setTaskActive(null);
					$('#s3StorageRestoreStatus').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.restore.done"}');
				{rdelim} else if (pauseRequested) {ldelim}
					setTaskActive(null);
					$('#s3StorageRestoreStatus').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.paused"}');
				{rdelim} else {ldelim}
					s3RestoreLoop();
				{rdelim}
			{rdelim}, 'json').fail(function() {ldelim}
				setTaskActive(null);
				$('#s3StorageRestoreStatus').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.requestError"}');
			{rdelim});
		{rdelim}

		$('#s3StorageRestoreBtn').on('click', function() {ldelim}
			if (activeTask !== null) {ldelim} return false; {rdelim}
			if (!window.confirm('{translate|escape:"javascript" key="plugins.generic.s3Storage.restore.confirm"}')) {ldelim}
				return false;
			{rdelim}
			setTaskActive('restore');
			$('#s3StorageRestoreStatus').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.restore.running"}');
			s3RestoreLoop();
			return false;
		{rdelim});

		$('#s3StorageRestoreResetBtn').on('click', function() {ldelim}
			if (activeTask !== null) {ldelim} return false; {rdelim}
			var url = '{url router=\PKP\core\PKPApplication::ROUTE_COMPONENT op="manage" category="generic" plugin=$pluginName verb="restoreReset" escape=false}';
			$.post(url, {ldelim} 'csrfToken': field('csrfToken').val() {rdelim}, function() {ldelim}
				$('#s3StorageRestoreBar').css('width', '0%');
				$('#s3StorageRestoreLabel').text('0 / {$restoreState.total|escape} (0%)');
				$('#s3StorageRestoreCounters').empty();
				$('#s3StorageRestoreErrors').hide().empty();
				$('#s3StorageRestoreStatus').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.resetDone"}');
			{rdelim}, 'json');
			return false;
		{rdelim});

		// --- 4. Storage Health Audit & Orphan Cleaner ---
		var lastOrphanCount = 0;
		$('#s3StorageAuditBtn').on('click', function() {ldelim}
			if (activeTask !== null) {ldelim} return false; {rdelim}
			var url = '{url router=\PKP\core\PKPApplication::ROUTE_COMPONENT op="manage" category="generic" plugin=$pluginName verb="storageAudit" escape=false}';
			$('#s3StorageAuditStatus').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.audit.running"}');
			$('#s3StorageAuditBtn, #s3StorageDeleteOrphansBtn').prop('disabled', true);
			$.post(url, {ldelim} 'csrfToken': field('csrfToken').val() {rdelim}, function(json) {ldelim}
				$('#s3StorageAuditBtn').prop('disabled', false);
				if (!json || !json.status || !json.content) {ldelim}
					$('#s3StorageAuditStatus').text((json && json.content) ? json.content : '{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.requestError"}');
					return;
				{rdelim}
				var d = json.content;
				lastOrphanCount = Number(d.orphanCount) || 0;
				$('#s3StorageAuditStatus').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.audit.done"}');
				$('#s3AuditDbTotal').text(d.dbTotalFiles);
				$('#s3AuditBucket').text(d.bucketObjectCount + ' (' + d.bucketTotalFormatted + ')');
				$('#s3AuditLocal').text(d.inLocalCount + ' (' + d.localTotalFormatted + ')');
				$('#s3AuditBoth').text(d.bothCount);
				$('#s3AuditMissing').text(d.missingEverywhereCount + ' ({translate|escape:"javascript" key="plugins.generic.s3Storage.audit.published"}: ' + d.missingPublishedCount + ')');
				var galMissing = Number(d.missingPublishedGalleyCount) || 0;
				$('#s3AuditMissingGalleys').text(galMissing)
					.toggleClass('s3StorageErrText', galMissing > 0)
					.toggleClass('s3StorageOkText', galMissing === 0);
				if (d.missingPublishedGalleys && d.missingPublishedGalleys.length) {ldelim}
					var galLines = d.missingPublishedGalleys.map(function(g) {ldelim}
						var j = g.journal_name || g.journal_path || ('journal#' + g.journal_id);
						var t = g.article_title || '(untitled)';
						return '[' + j + '] #' + g.submission_id + ' — ' + t + ' — ' + g.path;
					{rdelim}).join('\n');
					$('#s3StorageMissingGalleyList').text(galLines).show();
				{rdelim} else {ldelim}
					$('#s3StorageMissingGalleyList').hide().empty();
				{rdelim}
				$('#s3AuditOrphans').text(d.orphanCount + ' (' + d.orphanFormatted + ')')
					.toggleClass('s3StorageWarnText', lastOrphanCount > 0);
				$('#s3StorageAuditResults').show();
				$('#s3StorageAuditExportBtn').toggle(Number(d.missingEverywhereCount) > 0);
				$('#s3StorageDeleteOrphansBtn').toggle(lastOrphanCount > 0).prop('disabled', lastOrphanCount <= 0);
				if (d.orphanKeys && d.orphanKeys.length) {ldelim}
					var lines = d.orphanKeys.map(function(it) {ldelim} return it.key + ' (' + it.size + ' B)'; {rdelim}).join('\n');
					$('#s3StorageOrphanList').text(lines).show();
				{rdelim} else {ldelim}
					$('#s3StorageOrphanList').hide().empty();
				{rdelim}
			{rdelim}, 'json').fail(function() {ldelim}
				$('#s3StorageAuditBtn').prop('disabled', false);
				$('#s3StorageAuditStatus').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.requestError"}');
			{rdelim});
			return false;
		{rdelim});

		$('#s3StorageDeleteOrphansBtn').on('click', function() {ldelim}
			if (activeTask !== null || lastOrphanCount <= 0) {ldelim} return false; {rdelim}
			if (!window.confirm('{translate|escape:"javascript" key="plugins.generic.s3Storage.audit.deleteOrphansConfirm"}')) {ldelim}
				return false;
			{rdelim}
			var url = '{url router=\PKP\core\PKPApplication::ROUTE_COMPONENT op="manage" category="generic" plugin=$pluginName verb="deleteOrphans" escape=false}';
			$('#s3StorageAuditBtn, #s3StorageDeleteOrphansBtn').prop('disabled', true);
			$('#s3StorageAuditStatus').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.audit.deletingOrphans"}');
			$.post(url, {ldelim} 'csrfToken': field('csrfToken').val() {rdelim}, function(json) {ldelim}
				$('#s3StorageAuditBtn').prop('disabled', false);
				if (!json || !json.status || !json.content) {ldelim}
					$('#s3StorageAuditStatus').text((json && json.content) ? json.content : '{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.requestError"}');
					return;
				{rdelim}
				var r = json.content;
				lastOrphanCount = 0;
				$('#s3StorageDeleteOrphansBtn').hide();
				$('#s3StorageOrphanList').hide().empty();
				$('#s3AuditOrphans').text('0 (0 B)').removeClass('s3StorageWarnText');
				$('#s3StorageAuditStatus').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.audit.deletedOrphans"}: ' + r.deleted + ' (' + r.reclaimedFormatted + ')');
			{rdelim}, 'json').fail(function() {ldelim}
				$('#s3StorageAuditBtn').prop('disabled', false);
				$('#s3StorageAuditStatus').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.requestError"}');
			{rdelim});
			return false;
		{rdelim});
	{rdelim});
</script>

<form class="pkp_form" id="s3StorageSettingsForm" method="post" action="{url router=\PKP\core\PKPApplication::ROUTE_COMPONENT op="manage" category="generic" plugin=$pluginName verb="settings" save=true}">
	{csrf}
	{include file="controllers/notification/inPlaceNotification.tpl" notificationId="s3StorageSettingsFormNotification"}

	<div id="s3StorageSettings">
		<p>{translate key="plugins.generic.s3Storage.settings.intro"}</p>

		{fbvFormArea id="s3StorageCredentials" title="plugins.generic.s3Storage.settings.title"}
			{fbvFormSection}
				{fbvElement type="select" id="s3StorageProvider" name="s3StorageProvider" from=$providerPresets selected="custom" translate=false label="plugins.generic.s3Storage.settings.provider" size=$fbvStyles.size.MEDIUM}
			{/fbvFormSection}
			{fbvFormSection}
				{fbvElement type="text" id="s3StorageEndpoint" name="endpoint" value=$endpoint required="true" label="plugins.generic.s3Storage.settings.endpoint" maxlength="255" size=$fbvStyles.size.LARGE}
				<p class="description">{translate key="plugins.generic.s3Storage.settings.endpoint.description"}</p>
			{/fbvFormSection}
			{fbvFormSection}
				{fbvElement type="text" id="s3StorageBucket" name="bucket" value=$bucket required="true" label="plugins.generic.s3Storage.settings.bucket" maxlength="128" size=$fbvStyles.size.MEDIUM inline=true}
				{fbvElement type="text" id="s3StorageRegion" name="region" value=$region label="plugins.generic.s3Storage.settings.region" maxlength="64" size=$fbvStyles.size.SMALL inline=true}
			{/fbvFormSection}
			{fbvFormSection}
				{fbvElement type="text" id="s3StorageAccessKey" name="accessKeyId" value=$accessKeyId required="true" label="plugins.generic.s3Storage.settings.accessKeyId" maxlength="255" size=$fbvStyles.size.MEDIUM inline=true}
				{if $hasSecretKey}
					{fbvElement type="text" id="s3StorageSecretKey" name="secretAccessKey" value="" placeholder="plugins.generic.s3Storage.settings.secretAccessKey.placeholder" label="plugins.generic.s3Storage.settings.secretAccessKey" maxlength="255" size=$fbvStyles.size.MEDIUM inline=true password="true"}
					<p class="description">{translate key="plugins.generic.s3Storage.settings.secretAccessKey.saved"}</p>
				{else}
					{fbvElement type="text" id="s3StorageSecretKey" name="secretAccessKey" value="" required="true" label="plugins.generic.s3Storage.settings.secretAccessKey" maxlength="255" size=$fbvStyles.size.MEDIUM inline=true password="true"}
				{/if}
			{/fbvFormSection}
			{fbvFormSection}
				{fbvElement type="text" id="s3StorageKeyPrefix" name="keyPrefix" value=$keyPrefix label="plugins.generic.s3Storage.settings.keyPrefix" maxlength="255" size=$fbvStyles.size.MEDIUM inline=true}
			{/fbvFormSection}
			{fbvFormSection list=true}
				{fbvElement type="checkbox" id="s3StoragePathStyle" name="usePathStyle" value="1" checked=$usePathStyle label="plugins.generic.s3Storage.settings.pathStyle"}
				{fbvElement type="checkbox" id="s3StorageVerifySsl" name="verifySsl" value="1" checked=$verifySsl label="plugins.generic.s3Storage.settings.verifySsl"}
			{/fbvFormSection}
			{fbvFormSection}
				<button type="button" class="button" id="s3StorageTestBtn">{translate key="plugins.generic.s3Storage.test.button"}</button>
				<span id="s3StorageTestResult"></span>
			{/fbvFormSection}
		{/fbvFormArea}

		{fbvFormArea id="s3StorageBehavior" title="plugins.generic.s3Storage.behavior.title"}
			{fbvFormSection}
				{fbvElement type="select" id="s3StorageMode" name="storageMode" from=$storageModes selected=$storageMode translate=false label="plugins.generic.s3Storage.behavior.storageMode" size=$fbvStyles.size.LARGE}
				<p class="description">{translate key="plugins.generic.s3Storage.behavior.storageMode.description"}</p>
			{/fbvFormSection}

			<div id="s3StorageBackupOptions" class="s3StorageCorsBox" style="display:none;">
				<strong>{translate key="plugins.generic.s3Storage.mirror.optionsTitle"}</strong>
				<p class="description">{translate key="plugins.generic.s3Storage.mirror.optionsDescription"}</p>
				{fbvFormSection list=true}
					{fbvElement type="checkbox" id="s3StorageMirrorDelete" name="mirrorDelete" value="1" checked=$mirrorDelete label="plugins.generic.s3Storage.mirror.delete"}
				{/fbvFormSection}
				{fbvFormSection}
					{fbvElement type="text" id="s3StorageMirrorTimeout" name="mirrorTimeout" value=$mirrorTimeout label="plugins.generic.s3Storage.mirror.timeout" size=$fbvStyles.size.SMALL inline=true}
					{fbvElement type="text" id="s3StorageMirrorRetries" name="mirrorRetries" value=$mirrorRetries label="plugins.generic.s3Storage.mirror.retries" size=$fbvStyles.size.SMALL inline=true}
				{/fbvFormSection}
			</div>

			<div id="s3StorageMirrorQueueBox" class="s3StorageCorsBox" style="{if $storageMode != 'backup' && $failedMirrorCount == 0}display:none;{/if}">
				<strong>{translate key="plugins.generic.s3Storage.mirror.queueTitle"}:</strong>
				<span id="s3StorageMirrorQueueCount" data-count="{$failedMirrorCount|escape}" class="{if $failedMirrorCount > 0}s3StorageErrText{else}s3StorageOkText{/if}">{$failedMirrorCount|escape}</span>
				<p class="description">{translate key="plugins.generic.s3Storage.mirror.queueDescription"}</p>
				<pre id="s3StorageMirrorQueueLog" class="s3StorageLogBox" style="{if !$failedMirrorLines}display:none;{/if}">{foreach from=$failedMirrorLines item=line}{$line|escape}
{/foreach}</pre>
				<div class="s3StorageActions">
					<button type="button" class="button" id="s3StorageRetryMirrorBtn" style="{if $failedMirrorCount == 0}display:none;{/if}">{translate key="plugins.generic.s3Storage.mirror.retryBtn"}</button>
					<button type="button" class="button" id="s3StorageClearMirrorBtn" style="{if $failedMirrorCount == 0}display:none;{/if}">{translate key="plugins.generic.s3Storage.mirror.clearBtn"}</button>
					<span id="s3StorageMirrorQueueStatus"></span>
				</div>
			</div>

			<div id="s3StorageOffloadOptions">
				{fbvFormSection}
					{fbvElement type="select" id="s3StorageServeMode" name="serveMode" from=$serveModes selected=$serveMode translate=false label="plugins.generic.s3Storage.behavior.serveMode" size=$fbvStyles.size.LARGE}
				{/fbvFormSection}

				<div id="s3StorageCorsBox" class="s3StorageCorsBox" style="display:none;">
					<strong>{translate key="plugins.generic.s3Storage.cors.title"}</strong>
					<p class="description">{translate key="plugins.generic.s3Storage.cors.description"} <code>{$siteOrigin|escape}</code></p>
					<pre id="s3StorageCorsJson" class="s3StorageCorsCode">{$corsPolicyJson|escape}</pre>
					<div class="s3StorageActions">
						<button type="button" class="button" id="s3StorageCopyCorsBtn">{translate key="plugins.generic.s3Storage.cors.copy"}</button>
						<button type="button" class="button" id="s3StorageTestCorsBtn">{translate key="plugins.generic.s3Storage.cors.test"}</button>
						<span id="s3StorageCorsResult"></span>
					</div>
				</div>

				{fbvFormSection}
					{fbvElement type="text" id="s3StoragePublicBaseUrl" name="publicBaseUrl" value=$publicBaseUrl label="plugins.generic.s3Storage.behavior.publicBaseUrl" maxlength="255" size=$fbvStyles.size.LARGE}
					<p class="description">{translate key="plugins.generic.s3Storage.behavior.publicBaseUrl.description"}</p>
				{/fbvFormSection}
				{fbvFormSection list=true}
					{fbvElement type="checkbox" id="s3StorageFullText" name="fullTextIndexing" value="1" checked=$fullTextIndexing label="plugins.generic.s3Storage.behavior.fullTextIndexing"}
				{/fbvFormSection}
				<p class="description">{translate key="plugins.generic.s3Storage.behavior.fullTextIndexing.description"}</p>
			</div>

			{fbvFormSection list=true}
				{fbvElement type="checkbox" id="s3StorageDeleteLocal" name="deleteLocalAfterUpload" value="1" checked=$deleteLocalAfterUpload label="plugins.generic.s3Storage.migrate.deleteLocal"}
			{/fbvFormSection}
			{fbvFormSection}
				{fbvElement type="text" id="s3StorageBatchSize" name="migrateBatchSize" value=$migrateBatchSize label="plugins.generic.s3Storage.migrate.batchSize" size=$fbvStyles.size.SMALL inline=true}
			{/fbvFormSection}
			<p id="s3StorageUnsavedHint" class="description s3StorageWarnText" style="display:none;">{translate key="plugins.generic.s3Storage.migrate.unsavedHint"}</p>
		{/fbvFormArea}

		{fbvFormArea id="s3StorageMigration" title="plugins.generic.s3Storage.migrate.title"}
			<p>{translate key="plugins.generic.s3Storage.migrate.intro"}</p>
			{fbvFormSection}
				<div class="s3StorageProgress">
					<div class="s3StorageProgressFill" id="s3StorageProgressBar" style="width: {$migrateState.pct|escape}%;"></div>
					<span class="s3StorageProgressLabel" id="s3StorageProgressLabel">{$migrateState.done|escape} / {$migrateState.total|escape} ({$migrateState.pct|escape}%)</span>
				</div>
				<div id="s3StorageCounters">
					{if $migrateState.lastFileId > 0}
						{translate key="plugins.generic.s3Storage.migrate.uploaded"}: <strong>{$migrateState.uploaded|escape}</strong> &nbsp;
						{translate key="plugins.generic.s3Storage.migrate.inCloud"}: <strong>{$migrateState.inCloud|escape}</strong> &nbsp;
						{translate key="plugins.generic.s3Storage.migrate.localDeleted"}: <strong>{$migrateState.localDeleted|escape}</strong> &nbsp;
						{translate key="plugins.generic.s3Storage.migrate.errors"}: <strong>{$migrateState.errorCount|escape}</strong>
					{/if}
				</div>
				<div id="s3StorageMigrateStatus">
					{if $migrateState.finished && $migrateState.lastFileId > 0}
						{translate key="plugins.generic.s3Storage.migrate.done"}
					{/if}
				</div>
				<pre id="s3StorageErrors" class="s3StorageLogBox" style="{if !$migrateState.errorLines}display:none;{/if}">{foreach from=$migrateState.errorLines item=line}{$line|escape}
{/foreach}</pre>
				<div class="s3StorageActions">
					<button type="button" class="button" id="s3StorageMigrateBtn">{translate key="plugins.generic.s3Storage.migrate.start"}</button>
					<button type="button" class="button" id="s3StoragePauseBtn" style="display:none;">{translate key="plugins.generic.s3Storage.migrate.pause"}</button>
					<button type="button" class="button" id="s3StorageMigrateResetBtn">{translate key="plugins.generic.s3Storage.migrate.reset"}</button>
					<button type="button" class="button" id="s3StorageExportErrorsBtn" style="{if $migrateState.errorCount == 0}display:none;{/if}">{translate key="plugins.generic.s3Storage.migrate.exportErrors"}</button>
				</div>
			{/fbvFormSection}

			<div class="s3StorageSubSection">
				<strong>{translate key="plugins.generic.s3Storage.cleanLocal.title"}</strong>
				<p class="description">{translate key="plugins.generic.s3Storage.cleanLocal.intro"}</p>
				<div class="s3StorageProgress">
					<div class="s3StorageProgressFill" id="s3StorageCleanBar" style="width: {$cleanState.pct|escape}%;"></div>
					<span class="s3StorageProgressLabel" id="s3StorageCleanLabel">{$cleanState.done|escape} / {$cleanState.total|escape} ({$cleanState.pct|escape}%)</span>
				</div>
				<div id="s3StorageCleanCounters">
					{if $cleanState.lastFileId > 0}
						{translate key="plugins.generic.s3Storage.migrate.localDeleted"}: <strong>{$cleanState.localDeleted|escape}</strong> &nbsp;
						{translate key="plugins.generic.s3Storage.cleanLocal.noLocal"}: <strong>{$cleanState.inCloud|escape}</strong> &nbsp;
						{translate key="plugins.generic.s3Storage.cleanLocal.skipped"}: <strong>{$cleanState.skipped|escape}</strong> &nbsp;
						{translate key="plugins.generic.s3Storage.migrate.errors"}: <strong>{$cleanState.errorCount|escape}</strong>
					{/if}
				</div>
				<div id="s3StorageCleanStatus"></div>
				<div class="s3StorageActions">
					<button type="button" class="button" id="s3StorageCleanLocalBtn">{translate key="plugins.generic.s3Storage.cleanLocal.start"}</button>
					<button type="button" class="button" id="s3StorageCleanPauseBtn" style="display:none;">{translate key="plugins.generic.s3Storage.migrate.pause"}</button>
					<button type="button" class="button" id="s3StorageCleanLocalResetBtn">{translate key="plugins.generic.s3Storage.migrate.reset"}</button>
				</div>
			</div>

			<div class="s3StorageSubSection">
				<strong>{translate key="plugins.generic.s3Storage.restore.title"}</strong>
				<p class="description">{translate key="plugins.generic.s3Storage.restore.intro"}</p>
				<div class="s3StorageProgress">
					<div class="s3StorageProgressFill" id="s3StorageRestoreBar" style="width: {$restoreState.pct|escape}%;"></div>
					<span class="s3StorageProgressLabel" id="s3StorageRestoreLabel">{$restoreState.done|escape} / {$restoreState.total|escape} ({$restoreState.pct|escape}%)</span>
				</div>
				<div id="s3StorageRestoreCounters">
					{if $restoreState.lastFileId > 0}
						{translate key="plugins.generic.s3Storage.restore.downloaded"}: <strong>{$restoreState.downloaded|escape}</strong> &nbsp;
						{translate key="plugins.generic.s3Storage.restore.alreadyLocal"}: <strong>{$restoreState.alreadyLocal|escape}</strong> &nbsp;
						{translate key="plugins.generic.s3Storage.migrate.errors"}: <strong>{$restoreState.errorCount|escape}</strong>
					{/if}
				</div>
				<div id="s3StorageRestoreStatus">
					{if $restoreState.finished && $restoreState.lastFileId > 0}
						{translate key="plugins.generic.s3Storage.restore.done"}
					{/if}
				</div>
				<pre id="s3StorageRestoreErrors" class="s3StorageLogBox" style="{if !$restoreState.errorLines}display:none;{/if}">{foreach from=$restoreState.errorLines item=line}{$line|escape}
{/foreach}</pre>
				<div class="s3StorageActions">
					<button type="button" class="button" id="s3StorageRestoreBtn">{translate key="plugins.generic.s3Storage.restore.start"}</button>
					<button type="button" class="button" id="s3StorageRestorePauseBtn" style="display:none;">{translate key="plugins.generic.s3Storage.migrate.pause"}</button>
					<button type="button" class="button" id="s3StorageRestoreResetBtn">{translate key="plugins.generic.s3Storage.migrate.reset"}</button>
				</div>
			</div>
		{/fbvFormArea}

		{fbvFormArea id="s3StorageAudit" title="plugins.generic.s3Storage.audit.title"}
			<p class="description">{translate key="plugins.generic.s3Storage.audit.intro"}</p>
			<div class="s3StorageActions">
				<button type="button" class="button" id="s3StorageAuditBtn">{translate key="plugins.generic.s3Storage.audit.run"}</button>
				<button type="button" class="button" id="s3StorageAuditExportBtn" style="display:none;">{translate key="plugins.generic.s3Storage.audit.exportCsv"}</button>
				<button type="button" class="button" id="s3StorageDeleteOrphansBtn" style="display:none;">{translate key="plugins.generic.s3Storage.audit.deleteOrphans"}</button>
				<span id="s3StorageAuditStatus"></span>
			</div>
			<div id="s3StorageAuditResults" style="display:none;">
				<table class="s3StorageAuditTable">
					<tr><th>{translate key="plugins.generic.s3Storage.audit.dbTotal"}</th><td id="s3AuditDbTotal">0</td></tr>
					<tr><th>{translate key="plugins.generic.s3Storage.audit.bucketTotal"}</th><td id="s3AuditBucket">0</td></tr>
					<tr><th>{translate key="plugins.generic.s3Storage.audit.localTotal"}</th><td id="s3AuditLocal">0</td></tr>
					<tr><th>{translate key="plugins.generic.s3Storage.audit.bothCopies"}</th><td id="s3AuditBoth">0</td></tr>
					<tr><th>{translate key="plugins.generic.s3Storage.audit.missingEverywhere"}</th><td id="s3AuditMissing">0</td></tr>
					<tr><th>{translate key="plugins.generic.s3Storage.audit.missingPublishedGalleys"}</th><td id="s3AuditMissingGalleys">0</td></tr>
					<tr><th>{translate key="plugins.generic.s3Storage.audit.orphanObjects"}</th><td id="s3AuditOrphans">0</td></tr>
				</table>
				<pre id="s3StorageMissingGalleyList" class="s3StorageLogBox" style="display:none;"></pre>
				<pre id="s3StorageOrphanList" class="s3StorageLogBox" style="display:none; color:#333;"></pre>
			</div>
		{/fbvFormArea}

		{fbvFormButtons}
		<p><span class="formRequired">{translate key="common.requiredField"}</span></p>
	</div>
</form>
