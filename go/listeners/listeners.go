package listeners

import laravel "go.laravel.com"

var All = []laravel.Listener{
	laravel.Listen(QueueScreenshot),
	laravel.Listen(QueueAnalysis),
	laravel.ListenQueued(QueueThumbnailDeletion),
}
