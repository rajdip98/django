from django import template

register = template.Library()


@register.filter
def duration_mmss(value):
    """Format a timedelta as 'M:SS' (or 'H:MM:SS' for an hour or more)."""
    if value is None:
        return "–"
    total = int(value.total_seconds())
    hours, rest = divmod(total, 3600)
    minutes, seconds = divmod(rest, 60)
    if hours:
        return f"{hours}:{minutes:02d}:{seconds:02d}"
    return f"{minutes}:{seconds:02d}"
