<?php
/**
 * Injected into the register's checkout area: which clinic patient this sale
 * will be recorded against, or a way to choose one before completing it.
 *
 * @var array|null $link       Row of fhcp_patient_links for the sale's customer, if linked
 * @var bool       $configured Whether the clinic connection is set up
 */
?>
<div class="col-xs-12" id="fhcp_register_patient" style="margin-top: .5em;">
    <?php if ($link !== null): ?>
        <div class="alert alert-success" style="margin-bottom: 0; padding: .5em .75em; text-align: left;">
            <span class="glyphicon glyphicon-ok">&nbsp;</span>
            <?= lang('FhcpPlugin.register_linked', [esc($link['patient_name']), esc($link['patient_id'])]) ?>
        </div>
    <?php elseif (!$configured): ?>
        <div class="alert alert-warning" style="margin-bottom: 0; padding: .5em .75em; text-align: left;">
            <?= lang('FhcpPlugin.not_configured') ?>
        </div>
    <?php else: ?>
        <div class="alert alert-info" style="margin-bottom: .5em; padding: .5em .75em; text-align: left;">
            <?= lang('FhcpPlugin.register_not_linked') ?>
        </div>
        <?= view('App\Plugins\FhcpPlugin\Views\patient_search') ?>
    <?php endif; ?>
</div>
