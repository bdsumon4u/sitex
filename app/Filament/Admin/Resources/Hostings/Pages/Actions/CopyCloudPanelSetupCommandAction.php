<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\Hostings\Pages\Actions;

use App\Models\Hosting;
use Filament\Actions\Action;
use Filament\Support\Colors\Color;

class CopyCloudPanelSetupCommandAction extends Action
{
    public static function make(?string $name = 'copy-cloudpanel-setup-command'): static
    {
        $publicKey = trim((string) Hosting::sshPublicKey());

        if ($publicKey === '') {
            return parent::make($name)
                ->label('Copy CloudPanel Setup Cmd')
                ->color(Color::Indigo)
                ->icon('heroicon-o-command-line')
                ->disabled()
                ->tooltip('SSH Public Key Not Found');
        }

        $safeKey = str_replace("'", "'\\''", $publicKey);

        $template = implode(' && ', [
            "U='__USER__'",
            "K='{$safeKey}'",
            'id -u "$U" >/dev/null 2>&1 || adduser --disabled-password --gecos "" "$U"',
            'install -d -m 700 -o "$U" -g "$U" "/home/$U/.ssh"',
            'grep -qxF "$K" "/home/$U/.ssh/authorized_keys" 2>/dev/null || printf \'%s\n\' "$K" >> "/home/$U/.ssh/authorized_keys"',
            'chmod 600 "/home/$U/.ssh/authorized_keys"',
            'chown "$U:$U" "/home/$U/.ssh/authorized_keys"',
            'CLPCTL=$(command -v clpctl || echo /usr/bin/clpctl)',
            'TEST_BIN=$([ -x /usr/bin/test ] && echo /usr/bin/test || echo /bin/test)',
            'USERDEL=$(command -v userdel || echo /usr/sbin/userdel)',
            'SH_BIN=$(command -v sh || echo /bin/sh)',
            'printf \'%s\n\' "$U ALL=(root) NOPASSWD: $CLPCTL" "$U ALL=(root) NOPASSWD: $TEST_BIN -d /home/*" "$U ALL=(root) NOPASSWD: $USERDEL" "$U ALL=(root) NOPASSWD: $SH_BIN -c *" > "/etc/sudoers.d/$U"',
            'chmod 440 "/etc/sudoers.d/$U"',
            'visudo -cf "/etc/sudoers.d/$U"',
            'echo "CloudPanel non-root user ready: $U"',
        ]);

        $cmdB64 = base64_encode($template);

        return parent::make($name)
            ->label('Copy CloudPanel Setup Cmd')
            ->color(Color::Indigo)
            ->icon('heroicon-o-command-line')
            ->tooltip('Copy single command to create non-root sudo user on your CloudPanel VPS')
            ->extraAttributes([
                'x-data' => "{ cmdB64: '{$cmdB64}' }",
                'x-on:click.prevent' => <<<'JS'
                    const raw = ($wire?.data?.username ?? '').trim();
                    const user = (raw && raw !== 'root' && /^[a-z_][a-z0-9_-]{0,31}$/.test(raw)) ? raw : 'sitex';
                    const cmd = atob(cmdB64).replace('__USER__', user);

                    if (navigator.clipboard && navigator.clipboard.writeText) {
                        navigator.clipboard.writeText(cmd).then(() => {
                            new FilamentNotification()
                                .title(`CloudPanel Setup Command Copied (user: ${user})`)
                                .body('Run this once as root on your CloudPanel VPS.')
                                .success()
                                .send();
                        }).catch(() => {
                            new FilamentNotification()
                                .title('Failed to copy to clipboard')
                                .body(window.location.protocol === 'https:'
                                    ? 'An error occurred while copying. Please try again.'
                                    : 'Clipboard API requires HTTPS.')
                                .danger()
                                .send();
                        });
                    } else {
                        new FilamentNotification()
                            .title('Clipboard not supported')
                            .body('Your browser does not support the Clipboard API.')
                            .danger()
                            .send();
                    }
                JS,
            ]);
    }
}
