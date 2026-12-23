from .models import Business


def business(request):
    if request.path.startswith(('/admin/', '/todos/')):
        return {}
    biz = Business.load()
    return {'biz': biz, 'labels': biz.labels, 'is_owner': request.user.is_superuser}
