<?php

use App\Plugins\PosImportPlugin\Libraries\ImportResult;

/**
 * The plugin's page: choose what a file holds, upload it, and see what the
 * import did.
 *
 * @var string             $kind            The list type selected in the form
 * @var list<string>       $kinds
 * @var array<int, string> $locations       Stock locations, id => name
 * @var int|null           $defaultLocation
 * @var ImportResult|null  $result
 * @var string|null        $error
 */
?>
<?= view('partial/header') ?>

<div class="container-fluid">
    <div class="row">
        <div class="col-sm-5">
            <legend><?= lang('PosImportPlugin.upload_title') ?></legend>

            <form action="<?= site_url('posimport/import') ?>" method="post" enctype="multipart/form-data" id="posimport_form">
                <?= csrf_field() ?>

                <div class="form-group">
                    <label for="posimport_file"><?= lang('PosImportPlugin.file') ?></label>
                    <input type="file" name="import_file" id="posimport_file" accept=".csv,text/csv" required>
                </div>

                <div class="form-group">
                    <label for="posimport_kind"><?= lang('PosImportPlugin.kind') ?></label>
                    <select name="kind" id="posimport_kind" class="form-control input-sm">
                        <?php foreach ($kinds as $option): ?>
                            <option value="<?= esc($option, 'attr') ?>" <?= $option === $kind ? 'selected' : '' ?>>
                                <?= esc(lang('PosImportPlugin.kind_' . $option)) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group" id="posimport_location_group">
                    <label for="posimport_location"><?= lang('PosImportPlugin.location') ?></label>
                    <select name="location_id" id="posimport_location" class="form-control input-sm">
                        <?php foreach ($locations as $locationId => $locationName): ?>
                            <option value="<?= (int) $locationId ?>" <?= $locationId === $defaultLocation ? 'selected' : '' ?>>
                                <?= esc($locationName) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <p class="help-block"><?= lang('PosImportPlugin.location_help') ?></p>
                </div>

                <button type="submit" class="btn btn-primary btn-sm">
                    <span class="glyphicon glyphicon-import">&nbsp;</span><?= lang('PosImportPlugin.import') ?>
                </button>
            </form>

            <hr>
            <p class="text-muted"><?= lang('PosImportPlugin.how_to_export') ?></p>
            <p class="text-muted"><?= lang('PosImportPlugin.repeat_safe') ?></p>
            <p class="text-muted"><?= lang('PosImportPlugin.not_carried') ?></p>
        </div>

        <div class="col-sm-7">
            <legend><?= lang('PosImportPlugin.result_title') ?></legend>

            <?php if ($error !== null): ?>
                <div class="alert alert-danger" id="posimport_error"><?= esc($error) ?></div>
            <?php elseif ($result === null): ?>
                <p class="text-muted"><?= lang('PosImportPlugin.result_none') ?></p>
            <?php else: ?>
                <div class="alert alert-<?= $result->skipped === [] ? 'success' : 'warning' ?>" id="posimport_summary">
                    <?= esc(lang('PosImportPlugin.result_summary', [
                        lang('PosImportPlugin.kind_' . $result->kind),
                        $result->created,
                        $result->updated,
                        count($result->skipped),
                    ])) ?>
                </div>

                <?php foreach (['skipped' => $result->skipped, 'warnings' => $result->warnings] as $section => $entries): ?>
                    <?php if ($entries !== []): ?>
                        <h5><?= lang('PosImportPlugin.result_' . $section) ?></h5>
                        <table class="table table-condensed table-hover" id="posimport_<?= $section ?>">
                            <thead>
                                <tr>
                                    <th style="width: 6em;"><?= lang('PosImportPlugin.line') ?></th>
                                    <th><?= lang('PosImportPlugin.reason') ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($entries as $entry): ?>
                                    <tr>
                                        <td><?= (int) $entry['line'] ?></td>
                                        <td><?= esc($entry['message']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<?= view('partial/footer') ?>

<script type="text/javascript">
    $(document).ready(function() {
        var kinds = <?= json_encode($kinds) ?>;

        function showLocation() {
            $('#posimport_location_group').toggle($('#posimport_kind').val() === 'items');
        }

        // The other POS names its downloads after the list, e.g.
        // customers_202612220814.csv, so the list type can be picked for you.
        $('#posimport_file').on('change', function() {
            var name = (this.files.length ? this.files[0].name : '').toLowerCase();

            $.each(kinds, function(index, kind) {
                if (name.indexOf(kind) === 0) {
                    $('#posimport_kind').val(kind);
                }
            });
            showLocation();
        });

        $('#posimport_kind').on('change', showLocation);
        $('#posimport_form').on('submit', function() {
            $(this).find('button[type=submit]').prop('disabled', true);
        });
        showLocation();
    });
</script>
