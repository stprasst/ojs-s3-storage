{**
 * plugins/generic/s3Storage/templates/settingsForm.tpl
 *
 * Copyright (c) 2026 Stefanus Eko Prasetyo
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * s3Storage plugin settings: bucket configuration, serving behavior and
 * the local-to-bucket migration panel.
 *}
<script>
	$(function() {ldelim}
		var $form = $('#s3StorageSettingsForm');

		// Attach the form handler for saving settings.
		$form.pkpHandler('$.pkp.controllers.form.AjaxFormHandler');

		// Helper: FBV text inputs append a random suffix to HTML id attributes,
		// so always locate form fields by their stable "name" attribute.
		function field(name) {ldelim}
			return $form.find('[name="' + name + '"]');
		{rdelim}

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
			notify.removeClass('isTranslatedContent').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.test.running"}');
			$.post(url, {ldelim}
				's3_endpoint': field('endpoint').val(),
				's3_region': field('region').val(),
				's3_bucket': field('bucket').val(),
				's3_accessKeyId': field('accessKeyId').val(),
				's3_secretAccessKey': field('secretAccessKey').val(),
				's3_usePathStyle': field('usePathStyle').is(':checked') ? 1 : 0,
				's3_keyPrefix': field('keyPrefix').val(),
				's3_verifySsl': field('verifySsl').is(':checked') ? 1 : 0,
				'csrfToken': field('csrfToken').val()
			{rdelim}, function(json) {ldelim}
				if (json && json.content && typeof json.content === 'object' && json.content.message) {ldelim}
					notify.text(json.content.message);
				{rdelim} else if (json && json.content) {ldelim}
					notify.text(String(json.content));
				{rdelim} else {ldelim}
					notify.text('{translate|escape:"javascript" key="plugins.generic.s3Storage.test.fail"}');
				{rdelim}
			{rdelim}, 'json').fail(function(xhr) {ldelim}
				notify.text('{translate|escape:"javascript" key="plugins.generic.s3Storage.test.fail"} (HTTP ' + (xhr && xhr.status ? xhr.status : '?') + ')');
			{rdelim});
			return false;
		{rdelim});

		// Migration loop: keep asking for batches until the server says finished.
		var migrating = false;
		function setMigrating(active) {ldelim}
			migrating = active;
			$('#s3StorageMigrateBtn, #s3StorageMigrateResetBtn').prop('disabled', active);
		{rdelim}

		function s3MigrateLoop() {ldelim}
			var url = '{url router=\PKP\core\PKPApplication::ROUTE_COMPONENT op="manage" category="generic" plugin=$pluginName verb="migrateBatch" escape=false}';
			var csrf = field('csrfToken').val();
			$.post(url, {ldelim} 'csrfToken': csrf {rdelim}, function(json) {ldelim}
				if (!json || !json.status) {ldelim}
					setMigrating(false);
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
					var list = s.errors.slice(0, 10).map(function(e) {ldelim} return e.join(' — '); {rdelim}).join('\n');
					$('#s3StorageErrors').text(list).show();
				{rdelim}
				if (s.finished) {ldelim}
					setMigrating(false);
					$('#s3StorageMigrateStatus').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.done"}');
				{rdelim} else {ldelim}
					s3MigrateLoop();
				{rdelim}
			{rdelim}, 'json').fail(function() {ldelim}
				setMigrating(false);
				$('#s3StorageMigrateStatus').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.requestError"}');
			{rdelim});
		{rdelim}

		// Confirm before enabling permanent local file deletion.
		field('deleteLocalAfterUpload').on('change', function() {ldelim}
			if ($(this).is(':checked')) {ldelim}
				if (!window.confirm('{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.deleteLocal.confirm"}')) {ldelim}
					$(this).prop('checked', false);
				{rdelim}
			{rdelim}
		{rdelim});

		$('#s3StorageMigrateBtn').on('click', function() {ldelim}
			if (migrating) {ldelim} return false; {rdelim}
			if (field('deleteLocalAfterUpload').is(':checked')) {ldelim}
				if (!window.confirm('{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.deleteConfirm"}')) {ldelim}
					return false;
				{rdelim}
			{rdelim}
			setMigrating(true);
			$('#s3StorageMigrateStatus').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.running"}');
			$('#s3StorageErrors').hide();
			s3MigrateLoop();
			return false;
		{rdelim});

		$('#s3StorageMigrateResetBtn').on('click', function() {ldelim}
			if (migrating) {ldelim} return false; {rdelim}
			if (!window.confirm('{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.resetConfirm"}')) {ldelim}
				return false;
			{rdelim}
			var url = '{url router=\PKP\core\PKPApplication::ROUTE_COMPONENT op="manage" category="generic" plugin=$pluginName verb="migrateReset" escape=false}';
			$.post(url, {ldelim} 'csrfToken': field('csrfToken').val() {rdelim}, function() {ldelim}
				$('#s3StorageProgressBar').css('width', '0%');
				$('#s3StorageProgressLabel').text('0 / {$migrateState.total|escape:"javascript"} (0%)');
				$('#s3StorageCounters').html('');
				$('#s3StorageErrors').text('').hide();
				$('#s3StorageMigrateStatus').text('{translate|escape:"javascript" key="plugins.generic.s3Storage.migrate.resetDone"}');
			{rdelim}, 'json');
			return false;
		{rdelim});
	{rdelim});
</script>

<form class="pkp_form" id="s3StorageSettingsForm" method="post" action="{url router=\PKP\core\PKPApplication::ROUTE_COMPONENT op="manage" category="generic" plugin=$pluginName verb="settings" save=true}">
	<div id="s3StorageSettings">
		{csrf}

		{include file="controllers/notification/inPlaceNotification.tpl" notificationId="s3StorageSettingsFormNotification"}

		{fbvFormArea id="s3StorageStorage" title="plugins.generic.s3Storage.settings.title"}
			<p>{translate key="plugins.generic.s3Storage.settings.intro"}</p>

			{fbvFormSection}
				{fbvElement type="select" id="s3StorageProvider" name="s3StorageProvider" from=$providerPresets selected='custom' translate=false label="plugins.generic.s3Storage.settings.provider" inline=true size=$fbvStyles.size.MEDIUM}
			{/fbvFormSection}
			{fbvFormSection}
				{fbvElement type="text" id="s3StorageEndpoint" name="endpoint" value=$endpoint required="true" label="plugins.generic.s3Storage.settings.endpoint" maxlength="255" size=$fbvStyles.size.LARGE}
				<p class="description">{translate key="plugins.generic.s3Storage.settings.endpoint.description"}</p>
			{/fbvFormSection}
			{fbvFormSection}
				{fbvElement type="text" id="s3StorageBucket" name="bucket" value=$bucket required="true" label="plugins.generic.s3Storage.settings.bucket" maxlength="63" size=$fbvStyles.size.MEDIUM inline=true}
				{fbvElement type="text" id="s3StorageRegion" name="region" value=$region label="plugins.generic.s3Storage.settings.region" maxlength="32" size=$fbvStyles.size.SMALL inline=true}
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
			{fbvFormSection list=true}
				{fbvElement type="checkbox" id="s3StorageOffload" name="offloadEnabled" value="1" checked=$offloadEnabled label="plugins.generic.s3Storage.behavior.offload"}
			{/fbvFormSection}
			<p class="description">{translate key="plugins.generic.s3Storage.behavior.offload.description"}</p>
			{fbvFormSection}
				{fbvElement type="select" id="s3StorageServeMode" name="serveMode" from=$serveModes selected=$serveMode translate=false label="plugins.generic.s3Storage.behavior.serveMode" size=$fbvStyles.size.LARGE}
			{/fbvFormSection}
			{fbvFormSection}
				{fbvElement type="text" id="s3StoragePublicBaseUrl" name="publicBaseUrl" value=$publicBaseUrl label="plugins.generic.s3Storage.behavior.publicBaseUrl" maxlength="255" size=$fbvStyles.size.LARGE}
				<p class="description">{translate key="plugins.generic.s3Storage.behavior.publicBaseUrl.description"}</p>
			{/fbvFormSection}
			{fbvFormSection list=true}
				{fbvElement type="checkbox" id="s3StorageFullText" name="fullTextIndexing" value="1" checked=$fullTextIndexing label="plugins.generic.s3Storage.behavior.fullTextIndexing"}
			{/fbvFormSection}
			<p class="description">{translate key="plugins.generic.s3Storage.behavior.fullTextIndexing.description"}</p>
			{fbvFormSection list=true}
				{fbvElement type="checkbox" id="s3StorageDeleteLocal" name="deleteLocalAfterUpload" value="1" checked=$deleteLocalAfterUpload label="plugins.generic.s3Storage.migrate.deleteLocal"}
			{/fbvFormSection}
			{fbvFormSection}
				{fbvElement type="text" id="s3StorageBatchSize" name="migrateBatchSize" value=$migrateBatchSize label="plugins.generic.s3Storage.migrate.batchSize" size=$fbvStyles.size.SMALL inline=true}
			{/fbvFormSection}
		{/fbvFormArea}

		{fbvFormArea id="s3StorageMigration" title="plugins.generic.s3Storage.migrate.title"}
			<p>{translate key="plugins.generic.s3Storage.migrate.intro"}</p>
			{fbvFormSection}
				<div class="pkp_progress_meter">
					<div class="pkp_progress_meter_inner" id="s3StorageProgressBar" style="width: {$migrateState.pct|escape}%;">
						<div class="pkp_progress_meter_bar"></div>
						<span class="pkp_progress_meter_status" id="s3StorageProgressLabel">{$migrateState.done|escape} / {$migrateState.total|escape} ({$migrateState.pct|escape}%)</span>
					</div>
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
				<pre id="s3StorageErrors" style="{if !$migrateState.errors}display:none; {/if}font-size:11px; color:#a00;">{foreach from=$migrateState.errors item=err name=errLoop}{if $smarty.foreach.errLoop.index < 10}{$err|@implode:" — "|escape}
{/if}{/foreach}</pre>
				<button type="button" class="button" id="s3StorageMigrateBtn">{translate key="plugins.generic.s3Storage.migrate.start"}</button>
				<button type="button" class="button" id="s3StorageMigrateResetBtn">{translate key="plugins.generic.s3Storage.migrate.reset"}</button>
			{/fbvFormSection}
		{/fbvFormArea}

		{fbvFormButtons}
		<p><span class="formRequired">{translate key="common.requiredField"}</span></p>
	</div>
</form>
