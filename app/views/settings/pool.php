<?php

use RunnerDeck\Presentation\SettingsOverride;

?>
      <section
        class="settings-panel"
        id="panel-pool"
        data-tab-panel="pool"
      >
      <section class="settings-card">
        <h3>Automation</h3>
        <p class="settings-hint">What happens when a runner is idle, busy, or dies.</p>

        <label class="checkbox-label">
          <input
            type="checkbox"
            name="check_updates"
            value="1"
            <?= $current['checkUpdates'] ? 'checked' : '' ?>
          />
          Check GitHub for new RunnerDeck releases
        </label>
        <?= SettingsOverride::note('RUNNERDECK_CHECK_UPDATES') ?>

        <label class="checkbox-label">
          <input
            type="checkbox"
            name="auto_restart"
            value="1"
            <?= $current['autoRestart'] ? 'checked' : '' ?>
          />
          Auto-restart crashed runners
          <?= $help['autoRestart'] ?>
        </label>
        <?= SettingsOverride::note('RUNNERDECK_AUTO_RESTART') ?>

        <label class="checkbox-label">
          <input
            type="checkbox"
            name="scale_to_queue"
            value="1"
            <?= $current['scaleToQueue'] ? 'checked' : '' ?>
          />
          Start stopped slots when jobs are waiting on this label
          <?= $help['scale'] ?>
        </label>
        <?= SettingsOverride::note('RUNNERDECK_SCALE_TO_QUEUE') ?>

        <label class="checkbox-label">
          <input
            type="checkbox"
            name="autoscale"
            value="1"
            <?= !empty($current['autoscale']) ? 'checked' : '' ?>
          />
          Add and remove slots from the job queue
        </label>
        <p class="settings-hint">
          Off by default. After a matching job has waited, start stopped slots and add
          one slot if the pool is still below the maximum. After a quiet period, delete
          idle slots down to the minimum. Never deletes a busy runner. Needs watch-auto-restart.
        </p>
        <?= SettingsOverride::note('RUNNERDECK_AUTOSCALE') ?>

        <div class="settings-grid">
        <div class="settings-field">
          <label for="settings-autoscale-min">Autoscale minimum slots</label>
          <input
            type="number"
            class="settings-num"
            id="settings-autoscale-min"
            name="autoscale_min"
            min="1"
            max="30"
            step="1"
            value="<?= htmlspecialchars($current['autoscaleMin'] ?? '1') ?>"
          />
          <?= SettingsOverride::note('RUNNERDECK_AUTOSCALE_MIN') ?>
        </div>
        <div class="settings-field">
          <label for="settings-autoscale-max">Autoscale maximum slots</label>
          <input
            type="number"
            class="settings-num"
            id="settings-autoscale-max"
            name="autoscale_max"
            min="1"
            max="30"
            step="1"
            value="<?= htmlspecialchars($current['autoscaleMax'] ?? '4') ?>"
          />
          <?= SettingsOverride::note('RUNNERDECK_AUTOSCALE_MAX') ?>
        </div>
        <div class="settings-field">
          <label for="settings-autoscale-wait">Autoscale wait (seconds)</label>
          <input
            type="number"
            class="settings-num"
            id="settings-autoscale-wait"
            name="autoscale_wait_seconds"
            min="1"
            max="86400"
            step="1"
            value="<?= htmlspecialchars($current['autoscaleWaitSeconds'] ?? '60') ?>"
          />
          <?= SettingsOverride::note('RUNNERDECK_AUTOSCALE_WAIT_SECONDS') ?>
        </div>
        <div class="settings-field">
          <label for="settings-autoscale-idle">Autoscale quiet period (minutes)</label>
          <input
            type="number"
            class="settings-num"
            id="settings-autoscale-idle"
            name="autoscale_idle_minutes"
            min="1"
            max="1440"
            step="1"
            value="<?= htmlspecialchars($current['autoscaleIdleMinutes'] ?? '10') ?>"
          />
          <?= SettingsOverride::note('RUNNERDECK_AUTOSCALE_IDLE_MINUTES') ?>
        </div>
        </div>

        <div class="settings-grid">
        <div class="settings-field">
          <label for="settings-pool-cap">Pool cap (optional)</label>
          <input
            type="number"
            class="settings-num"
            id="settings-pool-cap"
            name="pool_cap"
            min="1"
            max="30"
            step="1"
            value="<?= htmlspecialchars($current['poolCap']) ?>"
            placeholder="no cap"
          />
          <p class="settings-hint">Never start more than this many slots (1–30). Leave blank for no cap.</p>
          <?= SettingsOverride::note('RUNNERDECK_POOL_CAP') ?>
        </div>

        <div class="settings-field">
          <label for="settings-idle-stop">Idle stop after (minutes, optional)</label>
          <input
            type="number"
            class="settings-num"
            id="settings-idle-stop"
            name="idle_stop_minutes"
            min="1"
            max="1440"
            step="1"
            value="<?= htmlspecialchars($current['idleStopMinutes']) ?>"
            placeholder="off"
          />
          <p class="settings-hint">
            Stop a slot that has been GitHub-idle this long. Off while jobs are queued.
            Needs watch-auto-restart.
          </p>
          <?= SettingsOverride::note('RUNNERDECK_IDLE_STOP_MINUTES') ?>
        </div>

        <label class="checkbox-label settings-span">
          <input
            type="checkbox"
            name="auto_clear_work"
            value="1"
            <?= $current['autoClearWork'] ? 'checked' : '' ?>
          />
          Delete <code>_work</code> after idle-stop or drain-stop (not after a regular Stop)
        </label>
        <?= SettingsOverride::note('RUNNERDECK_AUTO_CLEAR_WORK') ?>

        <div class="settings-field">
          <label for="settings-queue-wait">Queue wait alert (minutes, optional)</label>
          <input
            type="number"
            class="settings-num"
            id="settings-queue-wait"
            name="queue_wait_minutes"
            min="1"
            max="1440"
            step="1"
            value="<?= htmlspecialchars($current['queueWaitMinutes']) ?>"
            placeholder="off"
          />
          <p class="settings-hint">
            Fire the crash webhook once when a job waits this long on this label.
          </p>
          <?= SettingsOverride::note('RUNNERDECK_QUEUE_WAIT_MINUTES') ?>
        </div>

        <div class="settings-field">
          <label for="settings-long-job">Long job alert (minutes, optional)</label>
          <input
            type="number"
            class="settings-num"
            id="settings-long-job"
            name="long_job_minutes"
            min="1"
            max="1440"
            step="1"
            value="<?= htmlspecialchars($current['longJobMinutes']) ?>"
            placeholder="off"
          />
          <p class="settings-hint">
            Fire the crash webhook once when an in-progress job on this host has run this long.
          </p>
          <?= SettingsOverride::note('RUNNERDECK_LONG_JOB_MINUTES') ?>
        </div>

        <div class="settings-field">
          <label for="settings-min-disk">Minimum free disk (GiB)</label>
          <input
            type="number"
            class="settings-num"
            id="settings-min-disk"
            name="min_free_disk_gib"
            min="0"
            max="1000"
            step="1"
            value="<?= htmlspecialchars($current['minFreeDiskGib']) ?>"
          />
          <p class="settings-hint">
            Refuse starts when the pool filesystem has less than this free. 0 = off. Default 1.
          </p>
          <?= SettingsOverride::note('RUNNERDECK_MIN_FREE_DISK_GIB') ?>
        </div>

        <div class="settings-field">
          <label for="settings-min-ram">Minimum free RAM (MiB)</label>
          <input
            type="number"
            class="settings-num"
            id="settings-min-ram"
            name="min_free_ram_mib"
            min="0"
            max="1048576"
            step="1"
            value="<?= htmlspecialchars($current['minFreeRamMib']) ?>"
          />
          <p class="settings-hint">
            Refuse starts when Linux MemAvailable is below this. 0 = off. Default 256.
            Ignored when RAM cannot be read (macOS).
          </p>
          <?= SettingsOverride::note('RUNNERDECK_MIN_FREE_RAM_MIB') ?>
        </div>

        <div class="settings-field">
          <label for="settings-slot-cpu">Slot CPU cap (percent of one CPU)</label>
          <input
            type="number"
            class="settings-num"
            id="settings-slot-cpu"
            name="slot_cpu_percent"
            min="1"
            max="100"
            step="1"
            value="<?= htmlspecialchars($current['slotCpuPercent']) ?>"
            placeholder="off"
          />
          <p class="settings-hint">
            Linux cgroup v2 <code>cpu.max</code> when a slot starts. Off if blank.
            macOS and missing cgroup permissions fail open (the runner still starts).
          </p>
          <?= SettingsOverride::note('RUNNERDECK_SLOT_CPU_PERCENT') ?>
        </div>

        <div class="settings-field">
          <label for="settings-slot-mem">Slot memory cap (MiB)</label>
          <input
            type="number"
            class="settings-num"
            id="settings-slot-mem"
            name="slot_memory_max_mib"
            min="64"
            max="1048576"
            step="1"
            value="<?= htmlspecialchars($current['slotMemoryMaxMib']) ?>"
            placeholder="off"
          />
          <p class="settings-hint">cgroup v2 <code>memory.max</code> on start. 64–1048576. Blank = off.</p>
          <?= SettingsOverride::note('RUNNERDECK_SLOT_MEMORY_MAX_MIB') ?>
        </div>

        <div class="settings-field">
          <label for="settings-drain-timeout">Drain timeout (seconds)</label>
          <input
            type="number"
            class="settings-num"
            id="settings-drain-timeout"
            name="drain_timeout"
            min="1"
            max="3600"
            step="1"
            value="<?= htmlspecialchars($current['drainTimeout']) ?>"
          />
          <p class="settings-hint">Wait for GitHub <code>busy=false</code> before stop. 1–3600, default 600.</p>
          <?= SettingsOverride::note('RUNNERDECK_DRAIN_TIMEOUT') ?>
        </div>
        </div>

        <div class="settings-field">
          <label for="settings-run-schedule">Daily run schedule (optional)</label>
          <input
            type="text"
            id="settings-run-schedule"
            name="run_schedule"
            placeholder="mon-fri 09:00 18:00 America/New_York"
            value="<?= htmlspecialchars(SettingsOverride::fieldValue(
                'RUNNERDECK_RUN_SCHEDULE',
                $current['runSchedule']
            )) ?>"
          />
          <p class="settings-hint">
            Days, start, stop, and timezone. Outside those hours a busy runner finishes its job, then stops.
            Runners that were already stopped stay stopped. Needs watch-auto-restart.
          </p>
          <?= SettingsOverride::note('RUNNERDECK_RUN_SCHEDULE') ?>
        </div>

        <label class="checkbox-label">
          <input
            type="checkbox"
            name="bundle_snapshot"
            value="1"
            <?= $current['bundleSnapshot'] ? 'checked' : '' ?>
          />
          Daily host-bundle snapshot
        </label>
        <p class="settings-hint">
          Writes <code>storage/bundles/host-YYYY-MM-DD.json</code> (UTC day), keeps 7 files.
          TOTP is never included. Needs watch-auto-restart or an open dashboard tab.
        </p>
        <?= SettingsOverride::note('RUNNERDECK_BUNDLE_SNAPSHOT') ?>
        <label class="checkbox-label">
          <input
            type="checkbox"
            name="bundle_snapshot_secrets"
            value="1"
            <?= $current['bundleSnapshotSecrets'] ? 'checked' : '' ?>
          />
          Include crash webhook URL in the daily snapshot
        </label>
        <?= SettingsOverride::note('RUNNERDECK_BUNDLE_SNAPSHOT_SECRETS') ?>

        <div class="settings-field">
          <label for="settings-log-retention">Log retention (days, optional)</label>
          <input
            type="number"
            class="settings-num"
            id="settings-log-retention"
            name="log_retention_days"
            min="1"
            max="365"
            step="1"
            value="<?= htmlspecialchars($current['logRetentionDays']) ?>"
            placeholder="off"
          />
          <p class="settings-hint">
            Delete <code>runner.log</code>, <code>runner.log.1</code>, and
            <code>_diag</code> files older than this on idle slots. Never while
            the process is running. Never deletes <code>_work</code>. Needs watch.
          </p>
          <?= SettingsOverride::note('RUNNERDECK_LOG_RETENTION_DAYS') ?>
        </div>

        <div class="settings-field">
          <label for="settings-agent-sha">Pin runner package SHA-256 (optional)</label>
          <input
            type="text"
            id="settings-agent-sha"
            name="agent_sha"
            maxlength="64"
            spellcheck="false"
            value="<?= htmlspecialchars($current['agentSha']) ?>"
            placeholder="off"
          />
          <p class="settings-hint">
            Add and Upgrade agents only install this tarball. If GitHub omits the
            checksum, the pin is checked on the downloaded file instead.
          </p>
          <?= SettingsOverride::note('RUNNERDECK_AGENT_SHA') ?>
        </div>
      </section>
      </section>
