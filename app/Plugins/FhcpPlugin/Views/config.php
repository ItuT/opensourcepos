<?php
/** @var array $settings api_url, api_key_configured, instance_id */
?>

<?= form_open(site_url('plugins/saveConfig/fhcp'), ['id' => 'config_form', 'class' => 'form-horizontal']) ?>
<div id="config_wrapper">
    <fieldset id="config_info">

        <div id="plugins_header"><?= lang('FhcpPlugin.configuration') ?></div>
        <ul id="error_message_box" class="error_message_box"></ul>

        <p class="text-muted" style="padding: 0 1em;"><?= lang('FhcpPlugin.configuration_help') ?></p>

        <div class="form-group form-group-sm">
            <?= form_label(lang('FhcpPlugin.api_url'), 'api_url', ['class' => 'control-label col-xs-3']) ?>
            <div class="col-xs-8">
                <?= form_input([
                    'name'         => 'api_url',
                    'id'           => 'api_url',
                    'class'        => 'form-control input-sm',
                    'value'        => $settings['api_url'] ?? '',
                    'placeholder'  => 'https://',
                    'autocomplete' => 'off',
                ]) ?>
            </div>
        </div>

        <div class="form-group form-group-sm">
            <?= form_label(lang('FhcpPlugin.api_key'), 'api_key', ['class' => 'control-label col-xs-3']) ?>
            <div class="col-xs-8">
                <?= form_password([
                    'name'        => 'api_key',
                    'id'          => 'api_key',
                    'class'       => 'form-control input-sm',
                    'value'       => '',
                    'placeholder' => !empty($settings['api_key_configured'])
                        ? lang('FhcpPlugin.api_key_keep_placeholder')
                        : 'fhcpk_…',
                    'autocomplete' => 'new-password',
                ]) ?>
                <span class="help-block"><?= lang('FhcpPlugin.api_key_help') ?></span>
            </div>
        </div>

        <div class="form-group form-group-sm">
            <?= form_label(lang('FhcpPlugin.instance_id'), 'instance_id', ['class' => 'control-label col-xs-3']) ?>
            <div class="col-xs-8">
                <p class="form-control-static"><code><?= esc($settings['instance_id'] ?? '') ?></code></p>
            </div>
        </div>

        <button type="button" class="btn btn-default btn-sm" id="fhcp_test_connection" style="margin-left: 1em;">
            <span class="glyphicon glyphicon-transfer">&nbsp;</span><?= lang('FhcpPlugin.test_connection') ?>
        </button>

        <?= form_submit([
            'name'  => 'submit_fhcp',
            'id'    => 'submit_fhcp',
            'value' => lang('Common.submit'),
            'class' => 'btn btn-primary btn-sm pull-right',
        ]) ?>

    </fieldset>
</div>
<?= form_close() ?>

<script type="text/javascript">
    $(document).ready(function() {
        $('#fhcp_test_connection').on('click', function() {
            var $button = $(this).prop('disabled', true);

            $.post('<?= site_url('plugins/fhcp/testConnection') ?>', {
                api_url: $('#api_url').val(),
                api_key: $('#api_key').val()
            }, function(response) {
                $.notify({ message: response.message }, { type: response.success ? 'success' : 'danger' });
            }, 'json').always(function() {
                $button.prop('disabled', false);
            });
        });

        $('#config_form').validate($.extend(form_support.handler, {
            submitHandler: function(form) {
                $(form).ajaxSubmit({
                    success: function(response) {
                        $.notify({ message: response.message }, { type: response.success ? 'success' : 'danger' });
                        if (response.success) {
                            $('#plugin-config-modal').modal('hide');
                        }
                    },
                    dataType: 'json'
                });
            },
            errorLabelContainer: '#error_message_box'
        }));
    });
</script>
