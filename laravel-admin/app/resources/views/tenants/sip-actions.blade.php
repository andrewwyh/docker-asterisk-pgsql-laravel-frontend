<div class="actions">
<a href="{{ route('sip.index',[$tenant,$page,'edit'=>$id]) }}#editor">Edit</a>
<form method="post" action="{{ route('sip.destroy',[$tenant,$page,$id]) }}" onsubmit="return confirm('Delete these settings and any associated routes?')">@csrf @method('DELETE')
<button class="secondary">Delete</button></form>
</div>
