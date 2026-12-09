<table class="doc-header">
    <tr>
        @if ($logo_data_uri)
            <td class="doc-header-logo"><img src="{{ $logo_data_uri }}" alt="Logo"></td>
        @endif
        <td class="doc-header-company">
            <div class="doc-company-name">{{ $company['name'] ?? '-' }}</div>
            @if (! empty($company['tagline']))
                <div class="doc-company-tagline">{{ $company['tagline'] }}</div>
            @endif
            @if (! empty($company['office_address']))
                <div class="doc-company-address">{{ $company['office_address'] }}</div>
            @endif
        </td>
    </tr>
</table>
<div class="doc-header-rule"></div>
