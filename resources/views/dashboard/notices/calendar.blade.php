<x-calendar-feed
	:url="calendar_feed_url(auth()->user())"
	:name="config('app.name')"
	:title="__('Add your rehearsals and concerts to your calendar')"
	:text="__('Subscribe to see every date of your ensembles in your own calendar, each marked with your reply. It keeps up as dates and replies change.')"
/>
