@foreach($settingsForm['versions'] as $field => $version)
    <input type="hidden" name="_sseo_settings_versions[{{$field}}]" value="{{$version}}">
@endforeach
@if($settingsForm['different'] !== [])
    <div class="s-alert s-alert--warning">
        <div>
            <strong>@lang('sSeo::global.settings_current_values')</strong>
            <p>@lang('sSeo::global.settings_review_draft')</p>
            <dl>
                @foreach($settingsForm['different'] as $field => $value)
                    @php($label = str_ends_with($field, 'gtm_container_id') ? 'gtm_container_id' : (str_ends_with($field, 'ga4_measurement_id') ? 'ga4_measurement_id' : $field))
                    <dt>{{$settingsForm['labels'][$field] ?? __('sSeo::global.' . $label)}}{{ !isset($settingsForm['labels'][$field]) && $field !== $label ? ' (' . substr($field, 0, -strlen($label) - 1) . ')' : '' }}</dt>
                    <dd class="whitespace-pre-wrap break-words">{{$value}}</dd>
                @endforeach
            </dl>
        </div>
    </div>
@endif
