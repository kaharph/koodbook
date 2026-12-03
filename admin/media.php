<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
$user = require_admin();
$pageTitle = 'Media Storage';

$usage = upload_disk_usage($pdo);
$audit = audit_uploads($pdo);
$share = static fn(int $bytes): float => $usage['total_bytes'] > 0 ? ($bytes / $usage['total_bytes']) * 100 : 0.0;

require __DIR__ . '/../includes/header.php';
?>
<div class="narrow">
    <?php admin_nav('admin/media.php'); ?>

    <h1 style="margin-bottom:4px;">Media Storage</h1>
    <p style="color:var(--muted);margin-top:0;">Files on disk in <code>uploads/</code>, counted against the account that owns them.</p>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px;margin:20px 0;">
        <div class="card" style="text-align:center;padding:18px;">
            <div style="font-size:28px;font-weight:800;color:var(--green-forest);"><?= e(format_bytes($usage['total_bytes'])) ?></div>
            <div style="color:var(--muted);font-size:13px;">Total stored</div>
            <div style="color:var(--muted);font-size:12px;margin-top:4px;"><?= number_format($usage['total_files']) ?> files</div>
        </div>
        <div class="card" style="text-align:center;padding:18px;">
            <div style="font-size:28px;font-weight:800;color:var(--charcoal);"><?= number_format(count($usage['users'])) ?></div>
            <div style="color:var(--muted);font-size:13px;">Accounts with uploads</div>
        </div>
        <div class="card" style="text-align:center;padding:18px;">
            <div style="font-size:28px;font-weight:800;color:<?= $usage['orphaned_files'] ? '#b7791f' : 'var(--green-forest)' ?>;"><?= e(format_bytes($usage['orphaned_bytes'])) ?></div>
            <div style="color:var(--muted);font-size:13px;">Orphaned files</div>
            <div style="color:var(--muted);font-size:12px;margin-top:4px;"><?= number_format($usage['orphaned_files']) ?> not linked to any account</div>
        </div>
        <div class="card" style="text-align:center;padding:18px;">
            <div style="font-size:28px;font-weight:800;color:<?= $audit['missing'] ? '#9b2c2c' : 'var(--green-forest)' ?>;"><?= number_format(count($audit['missing'])) ?></div>
            <div style="color:var(--muted);font-size:13px;">Missing files</div>
            <div style="color:var(--muted);font-size:12px;margin-top:4px;">Referenced rows with no file</div>
        </div>
    </div>

    <div class="card" style="padding:20px;margin-bottom:16px;">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:10px;">
            <h2 style="margin:0;font-size:18px;">Storage per user</h2>
            <span style="color:var(--muted);font-size:13px;">Post images count for their author · profile photo and header for the account</span>
        </div>
        <?php if (!$usage['users']): ?>
            <p class="muted" style="margin:0;">No uploads on disk yet.</p>
        <?php else: ?>
            <table style="width:100%;border-collapse:collapse;font-size:14px;">
                <thead>
                    <tr style="text-align:left;color:var(--muted);font-size:12px;text-transform:uppercase;letter-spacing:.04em;">
                        <th style="padding:6px 8px 8px 0;">Account</th>
                        <th style="padding:6px 8px 8px 0;text-align:right;">Files</th>
                        <th style="padding:6px 8px 8px 0;text-align:right;">Stored</th>
                        <th style="padding:6px 0 8px;width:32%;">Share</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($usage['users'] as $row): ?>
                    <tr style="border-top:1px solid var(--border-light);">
                        <td style="padding:9px 8px 9px 0;">
                            <a class="title-link" href="<?= e(url('admin/user.php?id=' . (int)$row['id'])) ?>"><strong><?= e($row['name']) ?></strong></a>
                        </td>
                        <td style="padding:9px 8px 9px 0;text-align:right;color:var(--muted);"><?= number_format((int)$row['files']) ?></td>
                        <td style="padding:9px 8px 9px 0;text-align:right;font-variant-numeric:tabular-nums;"><?= e(format_bytes((int)$row['bytes'])) ?></td>
                        <td style="padding:9px 0;">
                            <div style="background:var(--border-light);border-radius:999px;height:8px;overflow:hidden;" role="img" aria-label="<?= e(sprintf('%.1f%% of stored media', $share((int)$row['bytes']))) ?>">
                                <div style="width:<?= e(sprintf('%.1f', max(1, $share((int)$row['bytes'])))) ?>%;height:100%;background:var(--green-forest);"></div>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>

    <div class="card" style="padding:20px;">
        <h2 style="margin:0 0 8px;font-size:18px;">Orphan cleanup</h2>
        <p style="color:var(--muted);margin:0 0 10px;font-size:14px;">
            Uploads no post or profile points at are never served again. Preview them first, then delete anything older than the age guard.
        </p>
        <pre style="background:var(--bg-soft,#f6f7f5);border-radius:8px;padding:12px;overflow:auto;font-size:13px;margin:0 0 10px;">php cleanup_uploads.php            # dry run
php cleanup_uploads.php --apply    # delete orphans older than 24h</pre>
        <?php if ($audit['orphaned']): ?>
            <p style="margin:0 0 6px;font-size:14px;"><?= number_format(count($audit['orphaned'])) ?> orphaned file(s), <?= e(format_bytes($audit['orphaned_bytes'])) ?>:</p>
            <ul style="margin:0;padding-left:20px;font-size:13px;color:var(--muted);max-height:240px;overflow:auto;">
                <?php foreach (array_slice($audit['orphaned'], 0, 50, true) as $path => $file): ?>
                    <li><code><?= e($path) ?></code> · <?= e(format_bytes((int)$file['size'])) ?></li>
                <?php endforeach; ?>
            </ul>
            <?php if (count($audit['orphaned']) > 50): ?><p class="muted" style="font-size:13px;">…and <?= number_format(count($audit['orphaned']) - 50) ?> more.</p><?php endif; ?>
        <?php else: ?>
            <p class="muted" style="margin:0;font-size:14px;">Every file on disk is linked to a post or profile.</p>
        <?php endif; ?>
    </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
