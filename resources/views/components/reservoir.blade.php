{{-- The assistant's mark: the reservoir itself, filled to where it stands now.

     Two sheets of water sliding past one another inside a round glass. The
     level comes from the same reading as the headline tile (`--fill`, written
     by the `assistant` store), so the mark in the header is also the smallest
     water gauge in the app. While an answer is being worked out the surface
     gets restless; that is the whole of the loading animation. --}}
<span {{ $attributes->merge(['class' => 'reservoir', 'aria-hidden' => 'true']) }}
      :class="$store.assistant.busy && 'reservoir--busy'"
      :style="`--fill: ${$store.assistant.fill}`"><i></i><i></i></span>
