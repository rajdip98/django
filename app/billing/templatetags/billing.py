from django import template

from ..gst import STATE_NAMES, indian_number, rupees_in_words

register = template.Library()


@register.filter
def inr(value):
    return '₹' + indian_number(value or 0)


@register.filter
def num(value):
    return indian_number(value or 0)


@register.filter
def qty(value):
    """12.000 -> 12, 1.500 -> 1.5"""
    return f'{value.normalize():f}'


register.filter('in_words', rupees_in_words)
register.filter('state_name', lambda code: STATE_NAMES.get(code, ''))
register.filter('slug', lambda text: text.lower().replace(' ', '-'))


@register.simple_tag(takes_context=True)
def nav(context, *names):
    match = context['request'].resolver_match
    return 'aria-current=page' if match and match.url_name in names else ''
