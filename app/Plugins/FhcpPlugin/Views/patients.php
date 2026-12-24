<?php
/**
 * The plugin's page: start a sale for a clinic patient, and see which sales
 * have been recorded in the clinic system.
 *
 * @var bool  $configured
 * @var array $counts  pending, sent, failed
 * @var array $entries Rows of fhcp_sale_sync, unsent first
 */

use App\Plugins\FhcpPlugin\Models\SaleSync;

$waiting = $counts[SaleSync::PENDING] + $counts[SaleSync::FAILED];
$labels  = [
    SaleSync::PENDING => ['warning', lang('FhcpPlugin.status_pending')],
    SaleSync::SENT    => ['success', lang('FhcpPlugin.status_sent')],
    SaleSync::FAILED  => ['danger', lang('FhcpPlugin.status_failed')],
];
?>
<?= view('partial/header') ?>

<div class="container-fluid">

    <?php if (!$configured): ?>
        <div class="alert alert-warning"><?= lang('FhcpPlugin.not_configured') ?></div>
    <?php endif; ?>

    <div class="row">
        <div class="col-sm-5">
            <legend><?= lang('FhcpPlugin.start_sale') ?></legend>
            <p class="text-muted"><?= lang('FhcpPlugin.start_sale_help') ?></p>
            <?php if ($configured): ?>
                <?= view('App\Plugins\FhcpPlugin\Views\patient_search') ?>
            <?php endif; ?>
        </div>

        <div class="col-sm-7">
            <legend>
                <?= lang('FhcpPlugin.sales_sent_to_clinic') ?>
                <?php if ($waiting > 0): ?>
                    <button type="button" class="btn btn-primary btn-sm pull-right" id="fhcp_retry_button">
                        <span class="glyphicon glyphicon-refresh">&nbsp;</span><?= lang('FhcpPlugin.retry_now') ?>
                    </button>
                <?php endif; ?>
            </legend>

            <p>
                <span class="label label-success"><?= lang('FhcpPlugin.status_sent') ?>: <?= (int) $counts[SaleSync::SENT] ?></span>
                <span class="label label-warning"><?= lang('FhcpPlugin.status_pending') ?>: <?= (int) $counts[SaleSync::PENDING] ?></span>
                <span class="label label-danger"><?= lang('FhcpPlugin.status_failed') ?>: <?= (int) $counts[SaleSync::FAILED] ?></span>
            </p>

            <table class="table table-hover table-condensed">
                <thead>
                    <tr>
                        <th><?= lang('FhcpPlugin.sale') ?></th>
                        <th><?= lang('FhcpPlugin.patient') ?></th>
                        <th><?= lang('FhcpPlugin.status') ?></th>
                        <th><?= lang('FhcpPlugin.detail') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($entries)): ?>
                        <tr><td colspan="4" class="text-muted"><?= lang('FhcpPlugin.no_sales_yet') ?></td></tr>
                    <?php else: ?>
                        <?php foreach ($entries as $entry): ?>
                            <?php [$tone, $label] = $labels[$entry['status']] ?? ['default', $entry['status']]; ?>
                            <tr>
                                <td>POS <?= (int) $entry['sale_id'] ?></td>
                                <td>#<?= esc($entry['patient_id']) ?></td>
                                <td><span class="label label-<?= esc($tone, 'attr') ?>"><?= esc($label) ?></span></td>
                                <td>
                                    <?php if ($entry['status'] === SaleSync::SENT): ?>
                                        <span class="text-muted"><?= esc($entry['updated_at']) ?></span>
                                    <?php else: ?>
                                        <?= esc((string) $entry['last_error']) ?>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?= view('partial/footer') ?>

<script type="text/javascript">
    $(document).ready(function() {
        $('#fhcp_retry_button').on('click', function() {
            var $button = $(this).prop('disabled', true);

            $.post('<?= site_url('fhcp/retry') ?>', {}, function(response) {
                $.notify({ message: response.message }, { type: response.success ? 'success' : 'warning' });
                window.setTimeout(function() {
                    window.location.reload();
                }, 1200);
            }, 'json').fail(function() {
                $button.prop('disabled', false);
            });
        });
    });
</script>
