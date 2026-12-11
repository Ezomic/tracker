<!DOCTYPE html>
<html>
<body style="font-family: sans-serif; color: #17181A; line-height: 1.5;">
    @foreach ($projects as $project)
        <h2 style="font-size: 18px; margin: 24px 0 8px;">{{ $project['project'] }}</h2>

        @if ($project['questions'] !== [])
            <p style="margin: 12px 0 4px;"><strong>Questions for you</strong></p>
            <ul style="margin: 0; padding-left: 20px;">
                @foreach (array_slice($project['questions'], 0, $listed) as $item)
                    <li><a href="{{ url("/issues/{$item['identifier']}?tab=ai") }}">{{ $item['identifier'] }}</a> {{ $item['title'] }} ({{ $item['count'] }} {{ $item['count'] === 1 ? 'question' : 'questions' }})</li>
                @endforeach
            </ul>
            @if (count($project['questions']) > $listed)
                <p style="color: #6b7280; font-size: 14px; margin: 4px 0;">And {{ count($project['questions']) - $listed }} more.</p>
            @endif
        @endif

        @if ($project['review'] !== [])
            <p style="margin: 12px 0 4px;"><strong>Ready for your review</strong></p>
            <ul style="margin: 0; padding-left: 20px;">
                @foreach (array_slice($project['review'], 0, $listed) as $item)
                    <li><a href="{{ url("/issues/{$item['identifier']}?tab=ai") }}">{{ $item['identifier'] }}</a> {{ $item['title'] }}</li>
                @endforeach
            </ul>
        @endif

        @if ($project['started'] !== [])
            <p style="margin: 12px 0 4px;"><strong>Claude started</strong> {{ implode(', ', $project['started']) }}</p>
        @endif

        @if ($project['failed'] !== [])
            <p style="margin: 12px 0 4px; color: #b42318;"><strong>Stopped without a result</strong> {{ implode(', ', $project['failed']) }}</p>
        @endif

        @if ($project['blocked'] > 0)
            <p style="color: #6b7280; font-size: 14px; margin: 12px 0 4px;">{{ $project['blocked'] }} {{ $project['blocked'] === 1 ? 'ticket waits' : 'tickets wait' }} on another ticket.</p>
        @endif
    @endforeach

    <p style="color: #6b7280; font-size: 14px; margin-top: 24px;">
        You get this because you are an owner of the organization or an admin of these projects.
    </p>
</body>
</html>
