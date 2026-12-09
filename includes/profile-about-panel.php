<section
    class="profile-about-panel owner-dashboard-panel"
    id="<?php echo $escape($profilePanelId); ?>"
    role="tabpanel"
    tabindex="0"
    aria-labelledby="<?php echo $escape($profilePanelTabId); ?>"
    data-owner-panel="<?php echo $escape($profilePanelId); ?>"
>
    <div class="profile-about-card">
        <div class="profile-about-avatar" aria-hidden="true">
            <?php echo $escape(mb_strtoupper(mb_substr((string) $profileUser['full_name'], 0, 1))); ?>
        </div>
        <div class="profile-about-copy">
            <p class="eyebrow">ABOUT ME</p>
            <h2><?php echo $escape($profileUser['full_name']); ?></h2>
            <p>Member since <?php echo $escape(date('F Y', strtotime((string) $profileUser['created_at']))); ?></p>
        </div>
    </div>
    <dl class="profile-account-details">
        <div>
            <dt>Email address</dt>
            <dd><?php echo $escape($profileUser['email']); ?></dd>
        </div>
        <div>
            <dt>Account type</dt>
            <dd><?php echo $escape($profileRoleLabel); ?></dd>
        </div>
        <div>
            <dt>Member since</dt>
            <dd><?php echo $escape(date('F Y', strtotime((string) $profileUser['created_at']))); ?></dd>
        </div>
    </dl>
</section>
