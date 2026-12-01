import { BackgroundColour, Stack } from '@black-pear-joggers/stack';
import { Button } from '@black-pear-joggers/button';
import { Container } from '@black-pear-joggers/container';
import { PortableText } from '@portabletext/react';
import { portableTextComponents } from '../core/portable-text/portable-text-components';
import { Cta, CtaPlug as CtaPlugType } from '../types/content.types';

interface CtaPlugProps {
  ctaPlug: CtaPlugType;
}

// Official, unmodified store badges (see public/badges). Both are rendered at
// the same visible height (48px); the Google Play PNG has built-in clear space
// (~12px at this size), so it is drawn taller and pulled back with negative
// margins to line up. Sizes are in px on purpose: the site's root font size is
// 18px, so rem-based utilities (h-12, -m-3) would scale the two badges apart.
const storeBadges = {
  'app-store': {
    src: '/badges/app-store-black.svg',
    alt: 'Download on the App Store',
    imgClassName: 'block h-[48px] w-auto max-w-none',
  },
  'google-play': {
    src: '/badges/google-play.png',
    alt: 'Get it on Google Play',
    imgClassName: 'block h-[72px] w-auto max-w-none -m-[12px]',
  },
};

function StoreBadge({ cta }: { cta: Cta }) {
  const badge = storeBadges[cta.badge];

  return (
    <a
      href={cta.link}
      className="inline-block overflow-hidden"
      rel="noopener"
      target="_blank"
    >
      <img
        src={badge.src}
        alt={badge.alt}
        className={badge.imgClassName}
      />
    </a>
  );
}

export function CtaPlug({ ctaPlug }: CtaPlugProps) {
  return (
    <Stack
      backgroundColour={ctaPlug.backgroundColour || BackgroundColour.Bright}
    >
      <Container>
        <h2>{ctaPlug.title}</h2>
        <PortableText
          components={portableTextComponents}
          value={ctaPlug.body}
        />

        {ctaPlug.ctas.map((cta) =>
          cta.badge && storeBadges[cta.badge] ? (
            <div
              className="inline-block align-top mr-4 mb-4 last:mr-0"
              key={cta.title}
            >
              <StoreBadge cta={cta} />
            </div>
          ) : (
            <div className="inline-block xs:mr-4 mb-4 sm:mb-0" key={cta.title}>
              <Button
                key={cta.title}
                text={cta.title}
                link={cta.link}
                colour={
                  ctaPlug.backgroundColour === BackgroundColour.Dark
                    ? BackgroundColour.Light
                    : undefined
                }
              />
            </div>
          )
        )}
      </Container>
    </Stack>
  );
}
