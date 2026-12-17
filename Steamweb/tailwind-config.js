// our updated Tailwind colors and fonts, shared by every page
tailwind.config = {
  theme: {
    extend: {
      colors: {
        nav: '#08171C',
        page: '#0E242B',
        panel: '#143340',
        raised: '#1B4352',
        accent: '#FF8A65',
        accentdk: '#C2502B',
        text: '#E6F2F5',
        muted: '#9DBBC4',
        success: '#A4D007',
        danger: '#FF6B85',
        platinum: '#B9E6FF',
        gold: '#E5B84B',
        silver: '#C0C6CC',
        bronze: '#C97C46',
        veryrare: '#C58BFF'
      },
      fontFamily: {
        sans: ['Inter', 'Arial', 'sans-serif'],
        mono: ['Consolas', 'Menlo', 'monospace']
      }
    }
  }
}