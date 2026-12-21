<?php

use RunnerDeck\Presentation\SettingsOverride;

?>
      <section
        class="settings-panel"
        id="panel-github"
        data-tab-panel="github"
      >
      <section class="settings-card">
        <h3>Repository</h3>
        <p class="settings-hint">Which GitHub org or repo this pool registers against.</p>

        <label for="settings-scope">Scope</label>
        <select id="settings-scope" name="scope">
          <option value="org" <?= $current['scope'] === 'org' ? 'selected' : '' ?>>Organization</option>
          <option value="repo" <?= $current['scope'] === 'repo' ? 'selected' : '' ?>>Single repo</option>
        </select>
        <?= SettingsOverride::note('RUNNERDECK_SCOPE') ?>

        <div id="settings-org-field" class="settings-field">
          <label for="settings-org">GitHub org</label>
          <input
            type="text"
            id="settings-org"
            name="org"
            placeholder="my-org"
            value="<?= htmlspecialchars($current['org']) ?>"
          />
          <?= SettingsOverride::note('RUNNERDECK_ORG') ?>
        </div>
        <div id="settings-repo-field" class="settings-field">
          <label for="settings-repo">Repo (owner/repo)</label>
          <input
            type="text"
            id="settings-repo"
            name="repo"
            placeholder="owner/repo"
            value="<?= htmlspecialchars($current['repo']) ?>"
          />
          <?= SettingsOverride::note('RUNNERDECK_REPO') ?>
        </div>

        <label for="settings-targets">More targets (optional)</label>
        <input
          type="text"
          id="settings-targets"
          name="targets"
          placeholder="other-org, owner/repo"
          value="<?= htmlspecialchars($current['targets'] ?? '') ?>"
        />
        <?= SettingsOverride::note('RUNNERDECK_TARGETS') ?>
        <p class="settings-hint">
          Extra orgs or owner/repo values, comma-separated. A new runner can be added to any of them.
          Existing runners stay on the target they were registered with.
        </p>

        <label for="settings-label">Runner label (optional)</label>
        <input
          type="text"
          id="settings-label"
          name="label"
          placeholder="self-hosted-runnerdeck"
          value="<?= htmlspecialchars($current['label']) ?>"
        />
        <?= SettingsOverride::note('RUNNERDECK_LABEL') ?>

        <label for="settings-extra-labels">Extra labels (optional)</label>
        <input
          type="text"
          id="settings-extra-labels"
          name="extra_labels"
          placeholder="linux,gpu"
          value="<?= htmlspecialchars($current['extraLabels']) ?>"
        />
        <?= SettingsOverride::note('RUNNERDECK_EXTRA_LABELS') ?>
        <p class="settings-hint">
          Extra labels apply on add and rename. Existing slots keep theirs until then.
        </p>
      </section>

      <section class="settings-card">
        <h3>GitHub App</h3>
        <p class="settings-hint">
          Optional app instead of <code>gh auth login</code>.
          Needs App ID, installation ID, and a PEM private key (stored in
          <code>storage/github_app.pem</code>, never in settings JSON).
          <a href="https://github.com/AnikethTS/RunnerDeck/blob/main/docs/github-app.md">Setup guide</a>.
        </p>
        <div class="settings-grid">
        <div class="settings-field">
          <label for="settings-github-app-id">App ID (optional)</label>
          <input
            type="number"
            class="settings-num"
            id="settings-github-app-id"
            name="github_app_id"
            min="1"
            step="1"
            value="<?= htmlspecialchars($current['githubAppId']) ?>"
            placeholder="off"
          />
          <?= SettingsOverride::note('RUNNERDECK_GITHUB_APP_ID') ?>
        </div>
        <div class="settings-field">
          <label for="settings-github-app-install">Installation ID (optional)</label>
          <input
            type="number"
            class="settings-num"
            id="settings-github-app-install"
            name="github_app_installation_id"
            min="1"
            step="1"
            value="<?= htmlspecialchars($current['githubAppInstallationId']) ?>"
            placeholder="off"
          />
          <?= SettingsOverride::note('RUNNERDECK_GITHUB_APP_INSTALLATION_ID') ?>
        </div>
        </div>
        <div class="settings-field">
          <label for="settings-github-app-pem">Private key PEM</label>
          <textarea
            id="settings-github-app-pem"
            name="github_app_private_key"
            rows="4"
            placeholder="<?= $current['githubAppKeyPresent']
                ? 'Key is saved. Paste a new PEM to replace it.'
                : '-----BEGIN PRIVATE KEY-----' ?>"
          ></textarea>
          <p class="settings-hint">
            Leave blank to keep the saved key. Org scope needs
            Self-hosted runners read/write. Repo scope needs Administration
            read/write. Both need Actions read and Metadata read.
          </p>
        </div>
      </section>
      </section>
