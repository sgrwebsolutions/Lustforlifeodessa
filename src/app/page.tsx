const amenities = [
  { title: "Sea-view suites", desc: "Panoramic Black Sea vistas from select rooms." },
  { title: "Rooftop terrace", desc: "Sunrise coffee and evening wine under open sky." },
  { title: "Concierge", desc: "Theatre tickets, harbour walks, and local secrets." },
  { title: "Breakfast", desc: "Seasonal Odessa fare, baked fresh each morning." },
];

export default function Home() {
  return (
    <div className="min-h-screen">
      <header className="fixed inset-x-0 top-0 z-50 border-b border-white/10 bg-[#1a4d5c]/90 backdrop-blur-md">
        <nav className="mx-auto flex max-w-6xl items-center justify-between px-6 py-4">
          <span className="font-display text-xl tracking-wide text-white">
            Lust for Life
          </span>
          <div className="hidden gap-8 text-sm font-medium text-white/90 sm:flex">
            <a href="#rooms" className="hover:text-[#c9a962]">
              Rooms
            </a>
            <a href="#experience" className="hover:text-[#c9a962]">
              Experience
            </a>
            <a href="#contact" className="hover:text-[#c9a962]">
              Contact
            </a>
          </div>
          <a
            href="#contact"
            className="rounded-full bg-[#c9a962] px-5 py-2 text-sm font-semibold text-[#1c1917] transition hover:bg-[#d4b872]"
          >
            Book a stay
          </a>
        </nav>
      </header>

      <section className="relative flex min-h-screen items-center justify-center overflow-hidden bg-[#1a4d5c] pt-20">
        <div
          className="absolute inset-0 opacity-30"
          style={{
            backgroundImage:
              "radial-gradient(circle at 20% 80%, #c9a962 0%, transparent 50%), radial-gradient(circle at 80% 20%, #2d7a8f 0%, transparent 40%)",
          }}
        />
        <div className="relative z-10 mx-auto max-w-4xl px-6 text-center">
          <p className="mb-4 text-sm font-semibold uppercase tracking-[0.3em] text-[#c9a962]">
            Odessa · Ukraine
          </p>
          <h1 className="font-display text-5xl leading-tight text-white sm:text-7xl">
            Where the sea meets
            <br />
            <em className="text-[#c9a962] not-italic">elegant living</em>
          </h1>
          <p className="mx-auto mt-6 max-w-xl text-lg text-white/80">
            A boutique hotel steps from the harbour — refined rooms, warm
            hospitality, and the rhythm of the Black Sea coast.
          </p>
          <div className="mt-10 flex flex-wrap justify-center gap-4">
            <a
              href="#contact"
              className="rounded-full bg-[#c9a962] px-8 py-3 font-semibold text-[#1c1917] transition hover:bg-[#d4b872]"
            >
              Reserve your room
            </a>
            <a
              href="#experience"
              className="rounded-full border border-white/40 px-8 py-3 font-semibold text-white transition hover:border-[#c9a962] hover:text-[#c9a962]"
            >
              Explore the hotel
            </a>
          </div>
        </div>
      </section>

      <section id="rooms" className="mx-auto max-w-6xl px-6 py-24">
        <div className="mb-16 text-center">
          <h2 className="font-display text-4xl text-[#1a4d5c] sm:text-5xl">
            Rooms &amp; suites
          </h2>
          <p className="mt-4 text-lg text-stone-600">
            Thoughtfully designed spaces with natural light and coastal calm.
          </p>
        </div>
        <div className="grid gap-8 sm:grid-cols-3">
          {[
            { name: "Classic", price: "from €89 / night" },
            { name: "Deluxe Sea View", price: "from €129 / night" },
            { name: "Penthouse", price: "from €199 / night" },
          ].map((room) => (
            <article
              key={room.name}
              className="overflow-hidden rounded-2xl border border-stone-200 bg-white shadow-sm transition hover:shadow-md"
            >
              <div className="aspect-[4/3] bg-gradient-to-br from-[#1a4d5c] to-[#2d7a8f]" />
              <div className="p-6">
                <h3 className="font-display text-2xl text-[#1a4d5c]">
                  {room.name}
                </h3>
                <p className="mt-2 text-sm text-stone-500">{room.price}</p>
              </div>
            </article>
          ))}
        </div>
      </section>

      <section
        id="experience"
        className="bg-[#1a4d5c] px-6 py-24 text-white"
      >
        <div className="mx-auto max-w-6xl">
          <h2 className="font-display text-center text-4xl sm:text-5xl">
            The experience
          </h2>
          <div className="mt-16 grid gap-8 sm:grid-cols-2 lg:grid-cols-4">
            {amenities.map((item) => (
              <div
                key={item.title}
                className="rounded-xl border border-white/15 bg-white/5 p-6 backdrop-blur-sm"
              >
                <h3 className="font-display text-xl text-[#c9a962]">
                  {item.title}
                </h3>
                <p className="mt-3 text-sm text-white/75">{item.desc}</p>
              </div>
            ))}
          </div>
        </div>
      </section>

      <section id="contact" className="mx-auto max-w-2xl px-6 py-24 text-center">
        <h2 className="font-display text-4xl text-[#1a4d5c]">
          Plan your visit
        </h2>
        <p className="mt-4 text-stone-600">
          Deribasivska Street · Odessa
          <br />
          <a
            href="mailto:hello@lustforlifeodessa.com"
            className="text-[#1a4d5c] underline decoration-[#c9a962] underline-offset-4 hover:text-[#c9a962]"
          >
            hello@lustforlifeodessa.com
          </a>
        </p>
        <form className="mt-10 space-y-4 text-left">
          <input
            type="email"
            placeholder="Your email"
            className="w-full rounded-lg border border-stone-300 px-4 py-3 focus:border-[#1a4d5c] focus:outline-none focus:ring-2 focus:ring-[#1a4d5c]/20"
          />
          <textarea
            placeholder="Tell us about your stay…"
            rows={4}
            className="w-full rounded-lg border border-stone-300 px-4 py-3 focus:border-[#1a4d5c] focus:outline-none focus:ring-2 focus:ring-[#1a4d5c]/20"
          />
          <button
            type="button"
            className="w-full rounded-full bg-[#1a4d5c] py-3 font-semibold text-white transition hover:bg-[#2d7a8f]"
          >
            Send inquiry
          </button>
        </form>
      </section>

      <footer className="border-t border-stone-200 bg-white px-6 py-8 text-center text-sm text-stone-500">
        © {new Date().getFullYear()} Lust for Life Odessa. All rights reserved.
      </footer>
    </div>
  );
}
