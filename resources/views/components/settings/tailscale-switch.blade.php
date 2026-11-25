<flux:switch
    {{ $attributes }}
    :label="__('Route through Tailscale')"
    :description="__('For a server on your home network: send requests over your tailnet. Use its Tailscale IP, MagicDNS name, or a LAN address behind a subnet router. Connect under Integrations → Tailscale.')"
/>
