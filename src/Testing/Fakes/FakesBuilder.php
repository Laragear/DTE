<?php

namespace Laragear\Dte\Testing\Fakes;

trait FakesBuilder
{
    /**
     * Swap the builder with a fake that captures state instead of persisting.
     *
     * @return FakeDocumentBuilder|static
     */
    public static function fake()
    {
        // A binding, not an instance, so every facade call and injection of the
        // builder gets a new fake, as builders keep the document being built.
        app()->bind(static::getFacadeAccessor(), static::$fakeClass);

        static::clearResolvedInstance(static::getFacadeAccessor());

        return app(static::$fakeClass);
    }

    /**
     * Restore the original builder binding.
     */
    public static function restore(): void
    {
        static::clearResolvedInstances();

        app()->offsetUnset(static::getFacadeAccessor());
    }
}
