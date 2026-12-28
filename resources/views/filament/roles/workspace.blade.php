<div class="uhs-role-workspace">
    @foreach ($getChildSchema()->getComponents() as $component)
        {{ $component }}
    @endforeach
</div>
